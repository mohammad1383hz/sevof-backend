<?php

namespace App\Services\Research;

use App\Models\ArticleIdea;
use App\Models\Site;
use App\Services\JustSerpApiClient;
use App\Services\SearchApiIoAutocompleteClient;
use App\Support\ContentLanguage;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * قبل از نوشتن: صفحه‌ی اول گوگل برای عبارت هدف مقاله، و خود صفحه‌ی چند رقیب اول (طول متن و تیترها).
 * نتیجه در article_ideas.serp_data می‌ماند تا Brief از داده‌ی واقعی ساخته شود (شکاف رقبا، طول، منبع معتبر).
 * هیچ هوش مصنوعی صدا زده نمی‌شود؛ فقط یک جستجوی گوگل و چند دریافت صفحه‌ی هم‌زمان.
 */
class SerpCompetitorService
{
    private const FRESH_DAYS = 30;
    private const MAX_PAGES = 4;
    private const MAX_HEADINGS = 12;

    private const MARKETPLACES = ['digikala.com', 'torob.com', 'basalam.com', 'divar.ir', 'emalls.ir', 'snappshop.ir', 'technolife.ir', 'amazon.', 'aliexpress.', 'ebay.'];
    private const VIDEO = ['youtube.com', 'aparat.com', 'namasha.com'];
    private const FORUM = ['ninisite.com', 'reddit.com', 'quora.com', 'stackexchange.com', 'stackoverflow.com', '/forum', '/questions/'];
    private const SHOP_PATHS = ['/product/', '/products/', '/product-category/', '/shop/', '/category/', '/categories/', '/collections/', '/store/', '/cat/', '/p/', '/dkp-'];
    private const SHOP_HINTS = ['خرید', 'فروشگاه', 'فروش ', 'قیمت و ', 'محصولات', '› محصول', 'product', 'shop', 'category', '› کالا'];
    private const ARTICLE_HINTS = ['› blog', '› mag', 'وبلاگ', 'مجله', 'مقالات', 'آموزش', '› news', 'اخبار', 'راهنمای', 'چیست', 'چگونه', 'نکات', 'اصول', 'روش '];
    private const ARTICLE_PATHS = ['/blog', '/mag', '/article', '/post', '/news', '/learn', '/academy', '/wiki/', '/magazine', '/blogs/'];

    public function __construct(protected JustSerpApiClient $serp) {}

    /** @return array|null  null = جستجو ممکن نشد (Brief مثل قبل بدون داده‌ی رقبا ساخته می‌شود) */
    public function forIdea(ArticleIdea $idea, Site $site): ?array
    {
        // عنوان خودش عبارت جستجوی مقاله است (زاویه‌ی دقیق)؛ search_phrase گاهی فقط کلمه‌ی اصلیِ کلی‌تر است
        $query = trim((string) preg_replace('/[؟?!:،,|]+/u', ' ', (string) $idea->title));

        if ($query === '') {
            return null;
        }

        $cached = $idea->serp_data;
        if (is_array($cached) && ($cached['query'] ?? null) === $query
            && isset($cached['fetched_at']) && now()->diffInDays($cached['fetched_at'], true) < self::FRESH_DAYS) {
            return $cached;
        }

        $language = ContentLanguage::forSite($site);

        $options = ['language' => $language, 'country' => ContentLanguage::country($language)];
        try {
            $rows = $this->serp->search($query, $options);
        } catch (Throwable $e) {
            // JustSerp و Serper هر دو کلید فعال ندارند؛ کلید SearchAPI.io همان نتایج گوگل را می‌دهد
            try {
                $rows = SearchApiIoAutocompleteClient::fromConfig()->search($query, $options);
            } catch (Throwable $fallback) {
                Log::warning('SerpCompetitorService: search failed', ['idea_id' => $idea->id, 'query' => $query, 'error' => $e->getMessage().' | '.$fallback->getMessage()]);

                return null;
            }
        }

        if ($rows === []) {
            return null;
        }

        $own = $this->host((string) ($site->url ?: $site->domain));
        $results = collect($rows)->sortBy('position')->take(10)->values()->map(fn (array $r) => [
            'position' => (int) $r['position'],
            'title' => mb_substr(trim((string) $r['title']), 0, 110),
            'link' => (string) $r['link'],
            'domain' => $this->host((string) ($r['link'] ?: ($r['domain'] ?? ''))),
            'snippet' => mb_substr(trim((string) ($r['snippet'] ?? '')), 0, 160),
            'type' => $this->classify((string) ($r['link'] ?: 'https://'.($r['domain'] ?? '')), ($r['displayed_link'] ?? '').' '.$r['title']),
        ])->filter(fn ($r) => $r['domain'] !== '')
            ->map(fn ($r) => $r + ['own' => $own !== '' && $r['domain'] === $own])->values()->all();

        $pages = $this->readPages(collect($results)
            ->filter(fn ($r) => $r['link'] !== '' && ! $r['own'] && in_array($r['type'], ['article', 'other'], true))
            ->take(self::MAX_PAGES)
            ->pluck('link')
            ->all());

        foreach ($results as &$r) {
            if (isset($pages[$r['link']])) {
                $r += $pages[$r['link']];
            }
        }
        unset($r);

        $data = ['query' => $query, 'fetched_at' => now()->toIso8601String()] + $this->summarize($results);
        $data['results'] = $results;
        $data['references'] = $this->references($results, (string) (($idea->score_breakdown['demand']['phrase'] ?? null) ?: $query), $language);

        $idea->forceFill(['serp_data' => $data])->save();

        return $data;
    }

    /**
     * منبع بی‌طرف و قابل استناد برای لینک بیرونی مقاله: نتیجه‌ی مرجع/دولتی/دانشگاهی صفحه‌ی اول، وگرنه مقاله‌ی ویکی‌پدیای همان موضوع.
     * فقط آدرس‌هایی که واقعاً وجود دارند؛ نویسنده جز این‌ها لینک بیرونی نمی‌گذارد.
     *
     * @return array<int, array{title:string, url:string, snippet:string, source:string}>
     */
    protected function references(array $results, string $topic, string $language): array
    {
        $refs = collect($results)
            ->filter(fn ($r) => $r['link'] !== '' && ! $r['own'] && ($r['type'] === 'reference' || preg_match(self::AUTHORITY_HOSTS, $r['domain'])))
            ->map(fn ($r) => ['title' => $r['title'], 'url' => $r['link'], 'snippet' => $r['snippet'], 'source' => $r['domain']])
            ->values()
            ->all();

        $wiki = $this->wikipedia($topic, $language);
        if ($wiki && ! collect($refs)->contains('url', $wiki['url'])) {
            $refs[] = $wiki;
        }

        return array_slice($refs, 0, 3);
    }

    /** دولتی، دانشگاهی، سازمان‌های بین‌المللی و مرجع‌های پزشکی. */
    private const AUTHORITY_HOSTS = '/(\.gov(\.[a-z]{2})?$|\.ac\.ir$|\.edu(\.[a-z]{2})?$|(^|\.)who\.int$|(^|\.)britannica\.com$|(^|\.)mayoclinic\.org$)/';

    /**
     * مقاله‌ی ویکی‌پدیای هم‌زبان سایت که عنوانش واقعاً همین موضوع است (API رایگان؛ بدون کلید).
     *
     * @return array{title:string, url:string, snippet:string, source:string}|null
     */
    public function wikipedia(string $topic, string $language): ?array
    {
        $topic = trim($topic);
        if ($topic === '') {
            return null;
        }

        $lang = preg_match('/^[a-z]{2,3}$/', $language) ? $language : 'fa';
        $topicWords = $this->words($topic);

        // عنوان کامل («درمان شوره سر دکتر فلانی») در ویکی‌پدیا نیست؛ با کوتاه‌تر کردن از ته به موضوع اصلی («شوره سر») می‌رسیم
        $queries = [$topic];
        for ($n = count($topicWords) - 1; $n >= 2 && count($queries) < 3; $n--) {
            $queries[] = implode(' ', array_slice($topicWords, 0, $n));
        }

        foreach ($queries as $query) {
            $found = $this->wikipediaSearch($query, $lang, $topicWords);
            if ($found) {
                return $found;
            }
        }

        return null;
    }

    /** @return array{title:string, url:string, snippet:string, source:string}|null */
    protected function wikipediaSearch(string $query, string $lang, array $topicWords): ?array
    {
        try {
            $rows = Http::withUserAgent('SevofBot/1.0 (+'.rtrim((string) config('app.front_url'), '/').')')
                ->connectTimeout(4)
                ->timeout(8)
                ->get("https://{$lang}.wikipedia.org/w/api.php", [
                    'action' => 'query', 'list' => 'search', 'srsearch' => $query, 'srlimit' => 3, 'format' => 'json', 'utf8' => 1,
                ])
                ->json('query.search') ?? [];
        } catch (Throwable $e) {
            Log::info('SerpCompetitorService: wikipedia lookup failed', ['query' => $query, 'error' => $e->getMessage()]);

            return null;
        }

        foreach ($rows as $row) {
            $title = (string) ($row['title'] ?? '');
            $titleWords = $this->words($title);
            // عنوان ویکی‌پدیا باید خودِ موضوع باشد (بیشتر کلمه‌هایش در عبارت هدف)، نه صفحه‌ای که فقط اسمش را آورده
            if ($titleWords === [] || count(array_intersect($titleWords, $topicWords)) / count($titleWords) < 0.6 || str_contains($title, 'ابهام‌زدایی')) {
                continue;
            }

            return [
                'title' => $title,
                'url' => "https://{$lang}.wikipedia.org/wiki/".rawurlencode(str_replace(' ', '_', $title)),
                'snippet' => mb_substr(trim(html_entity_decode(strip_tags((string) ($row['snippet'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 0, 160),
                'source' => "{$lang}.wikipedia.org",
            ];
        }

        return null;
    }

    /** @return array<int, string> */
    protected function words(string $text): array
    {
        $text = strtr(mb_strtolower($text), ['ي' => 'ی', 'ك' => 'ک', "\u{200c}" => ' ', 'ۀ' => 'ه', 'آ' => 'ا']);

        return array_values(array_unique(array_filter(
            explode(' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)),
            fn ($w) => mb_strlen($w) >= 2 && ! in_array($w, ['و', 'در', 'با', 'از', 'به', 'برای', 'که', 'را', 'یا', 'the', 'of', 'and'], true),
        )));
    }

    /** نوع غالب صفحه‌ی اول، طول متن رقبا و طول پیشنهادی */
    protected function summarize(array $results): array
    {
        $types = array_count_values(array_column($results, 'type'));
        $commercial = ($types['shop'] ?? 0) + ($types['marketplace'] ?? 0);
        $articles = ($types['article'] ?? 0) + ($types['other'] ?? 0);

        $serpType = match (true) {
            $commercial >= 5 => 'commercial',
            $articles >= 6 => 'informational',
            default => 'mixed',
        };

        $words = collect($results)->pluck('words')->filter(fn ($w) => $w >= 300)->sort()->values();
        $median = $words->isEmpty() ? null : (int) $words->median();
        // کمی کامل‌تر از رقیب میانه، نه دو برابر: طول اضافه فقط کریدیت می‌خورد و برای گوگل ارزش نیست
        $recommended = $median ? (int) min(3000, max(700, round($median * 1.1 / 100) * 100)) : ($serpType === 'commercial' ? 1000 : null);

        return [
            'serp_type' => $serpType,
            'types' => $types,
            'own_position' => collect($results)->firstWhere('own', true)['position'] ?? null,
            'competitor_words' => $words->all(),
            'median_words' => $median,
            'recommended_words' => $recommended,
        ];
    }

    /**
     * shortcut: مستقیم از سرور خارج خوانده می‌شود؛ سایت‌هایی که IP خارجی را می‌بندند خوانده نمی‌شوند و فقط عنوان/خلاصه‌شان می‌ماند.
     * اگر سهم صفحه‌های خوانده‌نشده زیاد شد، از واسط crawler.relay بخوان.
     *
     * @return array<string, array{words:int, headings:array<int,string>}>
     */
    protected function readPages(array $urls): array
    {
        if ($urls === []) {
            return [];
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($urls) {
                foreach ($urls as $i => $url) {
                    $pool->as((string) $i)
                        ->withUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36')
                        ->connectTimeout(4)
                        ->timeout(8)
                        ->get($url);
                }
            });
        } catch (Throwable $e) {
            Log::warning('SerpCompetitorService: page fetch failed', ['error' => $e->getMessage()]);

            return [];
        }

        $out = [];
        foreach ($urls as $i => $url) {
            $response = $responses[(string) $i] ?? null;
            if ($response instanceof Response && $response->successful() && str_contains((string) $response->header('Content-Type'), 'html')) {
                $parsed = $this->parse($response->body());
                if ($parsed !== null) {
                    $out[$url] = $parsed;
                }
            }
        }

        return $out;
    }

    /** @return array{words:int, headings:array<int,string>}|null */
    public function parse(string $html): ?array
    {
        if (trim($html) === '') {
            return null;
        }

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        $xpath = new DOMXPath($dom);

        foreach (['//script', '//style', '//noscript', '//nav', '//header', '//footer', '//aside', '//form', '//svg', '//div[contains(@class,"comments")]', '//div[contains(@class,"sidebar")]', '//div[contains(@class,"related")]'] as $q) {
            foreach (iterator_to_array($xpath->query($q) ?: []) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $root = $xpath->query('//article')->item(0) ?? $xpath->query('//main')->item(0) ?? $xpath->query('//body')->item(0);
        if (! $root) {
            return null;
        }

        $text = (string) preg_replace('/\s+/u', ' ', $root->textContent);
        $words = count(array_filter(explode(' ', $text), fn ($w) => preg_match('/\p{L}/u', $w)));

        $headings = [];
        foreach ($xpath->query('.//h2 | .//h3', $root) ?: [] as $h) {
            $t = trim((string) preg_replace('/\s+/u', ' ', $h->textContent));
            // تیتر فرم دیدگاه و «مطالب مرتبط» جزو محتوای رقیب نیست
            if ($t !== '' && mb_strlen($t) <= 90 && ! in_array($t, $headings, true) && ! preg_match('/دیدگاه|لغو پاسخ|نظرات|ارسال نظر|مطالب مرتبط|مقالات مرتبط|comment|reply|related/iu', $t)) {
                $headings[] = $t;
            }
            if (count($headings) >= self::MAX_HEADINGS) {
                break;
            }
        }

        return $words >= 150 ? ['words' => $words, 'headings' => $headings] : null;
    }

    /**
     * نوع صفحه از روی آدرس؛ وقتی آدرس چیزی نمی‌گوید (یا گوگل آدرس واقعی را نداده) از عنوان و مسیر نمایشی گوگل.
     *
     * @param  string  $hint  عنوان نتیجه و مسیر نمایشی (sitename › blog › ...)
     */
    public function classify(string $url, string $hint = ''): string
    {
        $lower = mb_strtolower(rawurldecode($url));
        $host = $this->host($url);
        $path = (string) (parse_url($lower, PHP_URL_PATH) ?? '');
        $hasPath = trim($path, '/') !== '';

        foreach ([['marketplace', self::MARKETPLACES], ['video', self::VIDEO], ['forum', self::FORUM]] as [$type, $needles]) {
            foreach ($needles as $n) {
                if (str_contains($host, $n) || ($hasPath && str_contains($path, $n))) {
                    return $type;
                }
            }
        }

        if (str_contains($host, 'wikipedia.org')) {
            return 'reference';
        }
        foreach ([['shop', self::SHOP_PATHS], ['article', self::ARTICLE_PATHS]] as [$type, $needles]) {
            foreach ($needles as $n) {
                if ($hasPath && str_contains($path, $n)) {
                    return $type;
                }
            }
        }

        // عنوان صفحه‌های فروش در ایران تقریباً همیشه «خرید» یا «قیمت و ...» دارد؛ ولی «راهنمای خرید» مقاله است، پس مقاله اول
        $hint = mb_strtolower($hint);
        foreach (['article' => self::ARTICLE_HINTS, 'shop' => self::SHOP_HINTS] as $type => $needles) {
            foreach ($needles as $n) {
                if (str_contains($hint, $n)) {
                    return $type;
                }
            }
        }

        // بدون مسیر و با hint یعنی گوگل آدرس را پنهان کرده، نه اینکه صفحه‌ی اصلی باشد
        return $hasPath || $hint !== '' ? 'other' : 'homepage';
    }

    protected function host(string $url): string
    {
        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);

        return is_string($host) ? (string) preg_replace('/^www\./', '', mb_strtolower($host)) : '';
    }
}
