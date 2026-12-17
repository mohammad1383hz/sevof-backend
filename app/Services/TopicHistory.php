<?php

namespace App\Services;

use App\Models\ArticleIdea;
use App\Models\ProductSeoIdea;
use App\Models\Site;
use App\Models\WordpressArticle;
use App\Services\AI\TopicMatcher;
use App\Support\PersianText;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * موضوع‌هایی که سایت قبلاً دارد، تا ایده‌ی تازه (مقاله یا مقاله‌ی محصول) تکرار آن‌ها نباشد.
 * هیچ‌وقت همه‌ی عنوان‌ها به AI داده نمی‌شود؛ قیف از ارزان به گران:
 * ۱. مقایسه‌ی متنی (trigram حروف، بی‌هزینه): همان کلمات با ظاهر دیگر → حذف
 * ۲. بردار معنایی (یک بار برای هر عنوان، کش در دیتابیس): پیدا کردن چند عنوانِ نزدیک
 * ۳. مدل سبک فقط روی همان چند عنوان نزدیک تصمیم می‌گیرد «همان سؤال است یا نه»
 */
class TopicHistory
{
    /** تعداد مقاله‌های آخر خود سایت وقتی بردار معنایی در دسترس نیست */
    public const RECENT_POSTS = 5;

    /** شباهت متنی (Dice روی trigram) که از آن به بعد بدون AI «همان موضوع» است */
    public const LEXICAL_DUPLICATE = 0.8;

    /** از هر روش چند عنوانِ نزدیک برای داوری کنار هر ایده گذاشته می‌شود */
    protected const SHORTLIST = 5;

    /** کمتر از این، عنوان آن‌قدر دور است که ارزش داوری ندارد */
    protected const MIN_LEXICAL = 0.3;

    protected const MIN_SEMANTIC = 0.55;

    /** تعداد عنوان‌های نزدیک که پیش از تولید به AI نشان داده می‌شود */
    protected const RELATED_IN_PROMPT = 10;

    /** کلمه‌هایی که موضوع را عوض نمی‌کنند (سؤالی، کلیشه‌ای، ربط) */
    protected const FILLER = [
        'و', 'در', 'به', 'از', 'که', 'با', 'را', 'ها', 'های', 'این', 'ان', 'برای', 'تا', 'یا', 'هم', 'است', 'هست', 'یک', 'می', 'بر',
        'چه', 'چرا', 'چگونه', 'چطور', 'کدام', 'چیست', 'چیه', 'بهترین', 'راهنمای', 'راهنما', 'کامل', 'معرفی', 'بررسی',
        'نکات', 'نکته', 'اموزش', 'انواع', 'تمام', 'همه', 'باید', 'شود', 'کنید', 'کردن', 'دارد', 'شما', 'روی', 'بین',
        'مورد', 'اگر', 'علت', 'علل', 'دلیل', 'دلایل', 'عوامل', 'نحوه', 'جامع', 'ساده', 'سریع', 'مهم', 'ترین',
    ];

    public function __construct(protected RelatedArticleLinkService $text, protected TopicMatcher $matcher) {}

    /** @return Collection<int, string> عنوان آخرین مقاله‌های خود سایت (نه یوتیکس)، جدیدترین اول */
    public function recentSitePosts(Site $site, int $limit = self::RECENT_POSTS): Collection
    {
        return WordpressArticle::where('site_id', $site->id)
            ->where('managed', false)
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('title')
            ->map(fn ($t) => $this->clean((string) $t))
            ->filter()
            ->values();
    }

    /** @return array<int, string> عنوان همه‌ی پست‌های خود صاحب سایت (نه یوتیکس)، پاک‌شده */
    public function sitePostTitles(Site $site): array
    {
        return WordpressArticle::where('site_id', $site->id)
            ->where('managed', false)
            ->pluck('title')
            ->map(fn ($t) => $this->clean((string) $t))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function recentPostsBlock(Site $site): string
    {
        return $this->titlesBlock(
            "The site owner's own most recent articles (already published on the site; do NOT suggest a topic that answers the same question or a reworded version of them):",
            $this->recentSitePosts($site)->all(),
        );
    }

    /**
     * عنوان همه‌ی چیزهایی که سایت دارد یا قبلاً پیشنهاد شده (بدون تکرار).
     *
     * @return array<int, string>
     */
    public function existingTitles(Site $site, bool $includeArticleIdeas = true, bool $includeProductIdeas = true): array
    {
        $titles = WordpressArticle::where('site_id', $site->id)->pluck('title');

        if ($includeArticleIdeas) {
            $titles = $titles->concat(ArticleIdea::where('website_id', $site->id)->pluck('title'));
        }

        if ($includeProductIdeas) {
            $titles = $titles->concat(ProductSeoIdea::where('site_id', $site->id)->pluck('title'));
        }

        return $titles->map(fn ($t) => $this->clean((string) $t))->filter()->unique()->values()->all();
    }

    /**
     * عنوان‌های موجودِ نزدیک به موضوع این دور (نه همه‌ی مقاله‌ها) برای پرامپت تولید؛
     * بی‌بردار معنایی، همان چند پست آخر سایت.
     *
     * @param  array<int, string>  $queries  نام Entity، کلمه‌ی کلیدی، نام محصول، درخواست کاربر
     * @param  array<int, string>  $existing
     */
    public function relatedTitlesBlock(Site $site, array $queries, array $existing): string
    {
        $queries = array_values(array_filter(array_map(fn ($q) => $this->clean((string) $q), $queries)));

        if ($existing === [] || $queries === []) {
            return $this->recentPostsBlock($site);
        }

        $vectors = $this->matcher->vectors([...$existing, ...$queries]);
        $queryVectors = array_values(array_intersect_key($vectors, array_flip($queries)));

        if ($queryVectors === []) {
            return $this->recentPostsBlock($site);
        }

        $scores = [];
        foreach ($existing as $title) {
            if (isset($vectors[$title])) {
                $scores[$title] = max(array_map(fn ($q) => TopicMatcher::cosine($q, $vectors[$title]), $queryVectors));
            }
        }
        arsort($scores);

        return $this->titlesBlock(
            'Articles this site already has on these topics (closest matches; do NOT suggest a topic that answers the same question or a reworded version of them; a narrower follow-up question is fine):',
            array_slice(array_keys($scores), 0, self::RELATED_IN_PROMPT),
        );
    }

    /**
     * کلمه‌ی کلیدیِ بلندی که عیناً در عنوان یک مقاله‌ی موجود آمده دیگر به AI داده نمی‌شود (بی‌هزینه).
     * کلمه‌ی کوتاه/عمومی (کمتر از ۳ کلمه‌ی معنادار) می‌ماند؛ زاویه‌ی تازه‌ی زیادی دارد.
     *
     * @param  array<int, array>  $keywords  هر کدام با کلید $field
     * @param  array<int, string>  $existing
     */
    public function dropCoveredKeywords(array $keywords, array $existing, string $field = 'base_keyword'): array
    {
        $covered = array_map(fn ($t) => implode('', $this->words($t)), $existing);

        return array_values(array_filter($keywords, function ($keyword) use ($covered, $field) {
            $words = $this->words((string) ($keyword[$field] ?? ''));

            if (count($words) < 3) {
                return true;
            }

            $joined = implode('', $words);
            foreach ($covered as $title) {
                if (str_contains($title, $joined)) {
                    Log::info('TopicHistory: covered keyword skipped', ['keyword' => $keyword[$field]]);

                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * ایده‌ای که همان موضوع یک عنوان موجود (یا ایده‌ی دیگری از همین دسته) است دور ریخته نمی‌شود:
     * در همان یک درخواست داوری، زاویه‌ی تازه‌ای روی همان موضوع می‌گیرد. فقط اگر بازنویسی نشد یا باز تکراری بود حذف می‌شود.
     *
     * @param  array<int, array>  $ideas  هر کدام با کلید title
     * @param  array<int, string>  $existing  خروجی existingTitles
     */
    public function dropDuplicates(Site $site, array $ideas, array $existing, string $logTag): array
    {
        // تکرار روی عنوانِ درست‌شده سنجیده می‌شود، نه روی ردیف کلمه‌ی کلیدی
        $ideas = $this->fixGrammar($site, $ideas, $logTag);
        $grams = array_map(fn ($t) => $this->fingerprint($t), $existing);
        $titles = array_map(fn ($idea) => $this->clean((string) ($idea['title'] ?? '')), $ideas);
        $vectors = $this->matcher->vectors([...$existing, ...$titles]);
        $ownPosts = $this->sitePostTitles($site);

        $survivors = [];
        $review = [];

        foreach ($ideas as $i => $idea) {
            $title = $titles[$i];
            if ($title === '') {
                continue;
            }

            $mine = $this->fingerprint($title);
            $lexical = array_map(fn ($other) => $this->lexical($mine, $other), $grams);
            $known = $lexical !== [] && max($lexical) >= self::LEXICAL_DUPLICATE;

            $shortlist = $this->shortlist($lexical, $existing, self::MIN_LEXICAL);
            if (isset($vectors[$title])) {
                $semantic = array_map(fn ($other) => isset($vectors[$other]) ? TopicMatcher::cosine($vectors[$title], $vectors[$other]) : 0.0, $existing);
                $shortlist = array_values(array_unique([...$shortlist, ...$this->shortlist($semantic, $existing, self::MIN_SEMANTIC)]));
            }

            if ($shortlist !== []) {
                $review[$i] = ['title' => $title, 'candidates' => $shortlist, 'known' => $known];
            }

            if (! $known) {
                $survivors[$i] = $idea;
                // ایده‌های بعدی همین دسته با این یکی هم مقایسه می‌شوند
                $existing[] = $title;
                $grams[] = $mine;
            }
        }

        $verdicts = $this->matcher->sameTopic($review, $site) ?? [];

        foreach ($review as $i => $item) {
            $verdict = $verdicts[$i] ?? false;

            if ($verdict === false && ! $item['known']) {
                continue;
            }

            unset($survivors[$i]);
            $rewrite = is_array($verdict) ? $this->clean($verdict['title'] ?? '') : '';
            $mine = $this->fingerprint($rewrite);
            $clash = $rewrite === '' || PersianText::isKeywordSalad($rewrite)
                || array_filter($grams, fn ($other) => $this->lexical($mine, $other) >= self::LEXICAL_DUPLICATE) !== [];

            if ($clash) {
                $this->logDrop($site, $logTag, $item['title'], $item['known'] ? 'lexical' : 'judge', implode(' | ', $item['candidates']));

                continue;
            }

            Log::info("{$logTag}: duplicate idea rewritten", ['site_id' => $site->id, 'from' => $item['title'], 'to' => $rewrite, 'matches' => implode(' | ', $item['candidates'])]);

            $idea = ['title' => $rewrite] + $ideas[$i];
            // بازنویسی دوباره داوری نمی‌شود؛ وقتی موضوعِ تکراری خودِ پستِ صاحب سایت بوده، تصمیم با اوست نه اتوماسیون
            $idea['duplicate_of_site_post'] = array_intersect($item['candidates'], $ownPosts) !== [];
            if (array_key_exists('meta_description', $idea) && ($verdict['meta_description'] ?? '') !== '') {
                $idea['meta_description'] = $verdict['meta_description'];
            }
            if (array_key_exists('outline', $idea)) {
                $idea['outline'] = []; // سرفصل‌ها مال موضوع قبلی بود
            }

            $survivors[$i] = $idea;
            $existing[] = $rewrite;
            $grams[] = $mine;
        }

        ksort($survivors);

        return array_values($survivors);
    }

    /**
     * عنوانی که از نظر دستور زبان غلط است («جارو برقی تعمیر قیمت») با مدل سبک درست می‌شود؛
     * درست‌نشدنی یا هنوز ردیف کلمه‌ی کلیدی → حذف. اگر مدل در دسترس نبود فقط قاعده‌ی متنی اعمال می‌شود.
     *
     * @param  array<int, array>  $ideas  هر کدام با کلید title
     */
    public function fixGrammar(Site $site, array $ideas, string $logTag): array
    {
        $titles = array_map(fn ($idea) => $this->clean((string) ($idea['title'] ?? '')), $ideas);
        $fixed = $this->matcher->fixTitles($titles, $site) ?? $titles;

        $kept = [];
        foreach ($ideas as $i => $idea) {
            $title = trim(str_replace(['«', '»', '"'], '', $fixed[$i] ?? ''));

            if ($title === '' || PersianText::isKeywordSalad($title)) {
                Log::info("{$logTag}: ungrammatical idea title dropped", ['site_id' => $site->id, 'title' => $titles[$i], 'fixed' => $title]);

                continue;
            }

            if ($title !== $titles[$i]) {
                Log::info("{$logTag}: idea title grammar fixed", ['site_id' => $site->id, 'from' => $titles[$i], 'to' => $title]);
            }

            $kept[] = ['title' => $title] + $idea;
        }

        return $kept;
    }

    /** شباهت متنی دو عنوان (۰ تا ۱) */
    public function similarity(string $a, string $b): float
    {
        return $this->lexical($this->fingerprint($a), $this->fingerprint($b));
    }

    /**
     * کلمه‌های معنادار عنوان: نیم‌فاصله چسبیده («ظرف‌شویی» = «ظرفشویی»)، عدد و کلمه‌ی پرکننده حذف، «ها/های» جمع بریده.
     *
     * @return array<int, string>
     */
    protected function words(string $title): array
    {
        $title = str_replace(["\u{200c}", "\u{200d}"], '', html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $normalized = $this->text->normalizePersianText($title);

        $words = [];
        foreach (explode(' ', $normalized) as $word) {
            if ($word === '' || ctype_digit($word) || in_array($word, self::FILLER, true)) {
                continue;
            }

            $word = preg_replace('/(?<=\p{L}{2})(های|ها)$/u', '', $word);
            $words[] = $word;
        }

        // عنوانی که همه‌اش کلمه‌ی پرکننده است: کل متن ملاک باشد
        return $words ?: ($normalized === '' ? [] : [str_replace(' ', '', $normalized)]);
    }

    /**
     * trigram حروف روی کلمه‌های معنادارِ به‌هم‌چسبیده («ظرف شویی» = «ظرفشویی» = «ظرف‌ها/ظرف»)
     * به‌اضافه‌ی مجموعه‌ی کلمه‌ها، چون trigram به ترتیب کلمه حساس است.
     *
     * @return array{grams: array<string, true>, words: array<string, true>}
     */
    protected function fingerprint(string $title): array
    {
        $words = $this->words($title);
        $joined = implode('', $words);
        $length = mb_strlen($joined);

        $grams = [];
        if ($length < 3) {
            $grams = $joined === '' ? [] : [$joined => true];
        }
        for ($i = 0; $i <= $length - 3; $i++) {
            $grams[mb_substr($joined, $i, 3)] = true;
        }

        return ['grams' => $grams, 'words' => array_fill_keys($words, true)];
    }

    /**
     * بیشترِ شباهت trigram و شباهت مجموعه‌ی کلمه‌ها؛ دومی «قیمت اتو موی لیز» و «اتو موی لیز قیمت و خرید» را یکی می‌بیند.
     * مجموعه‌ی کلمه فقط وقتی هر دو عنوان دست‌کم ۳ کلمه‌ی معنادار دارند، وگرنه یک کلمه‌ی مشترک زیادی وزن می‌گیرد.
     */
    protected function lexical(array $a, array $b): float
    {
        $words = min(count($a['words']), count($b['words'])) >= 3 ? $this->dice($a['words'], $b['words']) : 0.0;

        return max($this->dice($a['grams'], $b['grams']), $words);
    }

    protected function dice(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }

        return 2 * count(array_intersect_key($a, $b)) / (count($a) + count($b));
    }

    /** @return array<int, string> */
    protected function shortlist(array $scores, array $titles, float $min): array
    {
        arsort($scores);
        $picked = [];

        foreach ($scores as $index => $score) {
            if ($score < $min || count($picked) >= self::SHORTLIST) {
                break;
            }
            $picked[] = $titles[$index];
        }

        return $picked;
    }

    protected function clean(string $title): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    protected function titlesBlock(string $heading, array $titles): string
    {
        return $titles === [] ? '' : $heading."\n".implode("\n", array_map(fn ($t) => "- {$t}", $titles));
    }

    protected function logDrop(Site $site, string $tag, string $title, string $by, ?string $match): void
    {
        Log::info("{$tag}: duplicate idea dropped", ['site_id' => $site->id, 'title' => $title, 'by' => $by, 'matches' => $match]);
    }
}
