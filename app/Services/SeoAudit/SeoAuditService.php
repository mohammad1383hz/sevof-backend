<?php

namespace App\Services\SeoAudit;

use App\Jobs\RunSeoAuditJob;
use App\Models\SeoAudit;
use App\Models\SeoAuditIssue;
use App\Models\SeoAuditPage;
use App\Models\Site;
use App\Services\Wp\SiteSeoService;
use App\Support\PublicUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * «سئو دکتر»: کراول کامل سایت و پیدا کردن ایرادهای سئو، کاملاً قطعی و بدون هوش مصنوعی (رایگان).
 * کار در چند Job پشت سر هم انجام می‌شود: آماده‌سازی (robots، سایت‌مپ، بررسی‌های سطح سایت) ← کراول
 * صفحه‌ها ← بررسی تصاویر و لینک‌های خارجی ← تحلیل بین‌صفحه‌ای و امتیاز.
 * robots.txt و Crawl-delay رعایت می‌شوند و بین درخواست‌ها فاصله هست تا به سرور سایت فشار نیاید.
 */
class SeoAuditService
{
    public const HEAVY_IMAGE_BYTES = 204800;

    /** برای خواندن ابعاد تصویر کافی است (هدر JPEG/PNG/GIF/WebP حتی با EXIF بزرگ). */
    public const IMAGE_HEAD_BYTES = 262144;

    public const DEEP_LEVEL = 3;

    /** میانگین پاسخ صفحه‌ها بیشتر از این = سرور کند (گوگل هم صفحه‌ها را کمتر و دیرتر می‌خزد). */
    public const SLOW_SERVER_MS = 3000;

    /** اسکن یا ایجنتی که این‌قدر هیچ پیشرفتی نداشته، گیرکرده حساب می‌شود. */
    public const STALE_MINUTES = 30;

    /** صفحه‌ی موقت ضدربات: سقف حجم، مکث قبل از تلاش دوباره، و تعداد دفعات پشت‌سرهم تا توقف خزش. */
    public const BOT_WALL_MAX_BYTES = 8000;

    public const BOT_WALL_PAUSE_MS = 30000;

    public const BOT_WALL_STOP = 3;

    public const BOT_WALL_ERROR = 'The site\'s firewall or anti-DDoS service returns a temporary page ("Redirecting...") or a rate-limit error (418/429) to the Sevof scanner instead of the pages, so no real page could be read. Allow the Sevof scanner (SevofAuditBot) in your firewall or hosting panel and scan again; contact support for the server IP.';

    /**
     * کوکی‌هایی که هر میزبان داده (دیوار ضدربات آروان‌کلاد و مانند آن)؛ مثل مرورگر و گوگل‌بات
     * دوباره به همان میزبان فرستاده می‌شوند.
     *
     * @var array<string, array<string, string>>
     */
    protected array $cookies = [];

    /** چند بار پشت‌سرهم «ریدایرکت به همان آدرس با کوکی» دوباره امتحان شود */
    protected const CHALLENGE_RETRIES = 2;

    public function __construct(protected PageAnalyzer $analyzer, protected SiteSeoService $siteSeo) {}

    /** آخرین اسکن؛ اگر شکست خورده، آخرین نتیجه‌ی کامل جایش نشان داده می‌شود (خطا با lastFailed) */
    public function latest(Site $site): ?SeoAudit
    {
        $audit = $this->expireIfStale(SeoAudit::where('site_id', $site->id)->latest('id')->first());

        return $audit?->status === SeoAudit::STATUS_FAILED ? ($this->lastDone($site) ?? $audit) : $audit;
    }

    /** اسکن شکست‌خورده‌ای که بعد از نتیجه‌ی نشان‌داده‌شده آمده */
    public function lastFailed(Site $site, SeoAudit $shown): ?SeoAudit
    {
        $newest = SeoAudit::where('site_id', $site->id)->latest('id')->first();

        return $newest && $newest->id > $shown->id && $newest->status === SeoAudit::STATUS_FAILED ? $newest : null;
    }

    protected function lastDone(Site $site): ?SeoAudit
    {
        return SeoAudit::where('site_id', $site->id)->where('status', SeoAudit::STATUS_DONE)->latest('id')->first();
    }

    /**
     * هر صفحه و هر دسته ردیف اسکن را به‌روز می‌کند؛ اسکنی که ۳۰ دقیقه تکان نخورده Jobش از دست رفته است.
     * شکست‌خورده می‌شود تا کاربر دکمه‌ی «اسکن دوباره» را ببیند، نه چرخش بی‌پایان.
     */
    /** سقف زمان خزش: پایه، و برای اسکن بزرگ‌تر از ۵۰۰ صفحه هر ۶۰ صفحه یک دقیقه (تا ۴۵ دقیقه). */
    public static function crawlMinutes(int $pages): int
    {
        $base = (int) config('seobot.audit.max_crawl_minutes', 15);

        return $pages <= 500 ? $base : min(45, max($base, (int) ceil($pages / 60)));
    }

    public function expireIfStale(?SeoAudit $audit): ?SeoAudit
    {
        if ($audit && $audit->isRunning() && $audit->updated_at?->lt(now()->subMinutes(self::STALE_MINUTES))) {
            $audit->update(['status' => SeoAudit::STATUS_FAILED, 'error' => 'The scan stopped and did not resume; please scan again.', 'finished_at' => now()]);
        }

        return $audit;
    }

    /** @param  int|null  $pages  تعداد صفحه‌ای که کاربر انتخاب کرده (از نزدیک‌ترین به صفحه‌ی اصلی)؛ null = کامل */
    public function start(Site $site, ?int $pages = null): SeoAudit
    {
        $running = $this->expireIfStale(SeoAudit::where('site_id', $site->id)->whereIn('status', SeoAudit::RUNNING)->first());

        if ($running?->isRunning()) {
            return $running;
        }

        $max = (int) config('seobot.audit.max_pages', 2000);

        $audit = SeoAudit::create([
            'site_id' => $site->id,
            'status' => SeoAudit::STATUS_QUEUED,
            'start_url' => $this->startUrl($site),
            'max_pages' => max(1, min($pages ?? $max, $max)),
            'started_at' => now(),
        ]);

        // اسکن‌های خیلی قدیمی پاک می‌شوند (صفحه‌ها و ایرادها با cascade)
        // آخرین نتیجه‌ی کامل هیچ‌وقت پاک نمی‌شود، حتی پشت چند اسکن شکست‌خورده
        SeoAudit::where('site_id', $site->id)
            ->whereNotIn('status', SeoAudit::RUNNING)
            ->whereKeyNot($this->lastDone($site)?->id ?? 0)
            ->orderByDesc('id')
            ->skip((int) config('seobot.audit.keep_audits', 5))
            ->take(100)
            ->get()
            ->each->delete();

        RunSeoAuditJob::dispatch($audit->id);

        return $audit;
    }

    /**
     * «توقف و دیدن نتیجه تا اینجا»: خزش همین‌جا تمام و صفحه‌های خوانده‌شده تحلیل می‌شوند.
     * اسکنی که هنوز صفحه‌ای نخوانده لغو می‌شود.
     */
    public function stop(SeoAudit $audit): SeoAudit
    {
        if (! in_array($audit->status, [SeoAudit::STATUS_QUEUED, SeoAudit::STATUS_CRAWLING], true)) {
            return $audit;
        }

        if ($audit->status === SeoAudit::STATUS_QUEUED || $audit->pages_crawled === 0) {
            $audit->update(['status' => SeoAudit::STATUS_FAILED, 'error' => 'You cancelled the scan.', 'finished_at' => now()]);

            return $audit;
        }

        $audit->update(['status' => SeoAudit::STATUS_ANALYZING, 'site_checks' => ['crawl_stopped' => 'user'] + (array) $audit->site_checks]);

        return $audit;
    }

    /**
     * یک قدم از کار؛ true یعنی کار مانده و Job بعدی باید ادامه دهد.
     */
    public function step(SeoAudit $audit): bool
    {
        try {
            return match ($audit->status) {
                SeoAudit::STATUS_QUEUED => $this->prepare($audit),
                SeoAudit::STATUS_CRAWLING => $this->crawlBatch($audit),
                SeoAudit::STATUS_ANALYZING => $this->analyzeBatch($audit),
                default => false,
            };
        } catch (Throwable $e) {
            Log::error('[SeoAudit] failed', ['audit_id' => $audit->id, 'error' => $e->getMessage()]);
            $audit->update(['status' => SeoAudit::STATUS_FAILED, 'error' => Str::limit($e->getMessage(), 1000), 'finished_at' => now()]);

            return false;
        }
    }

    /** آدرس شروع از روی آدرس ثبت‌شده‌ی سایت. */
    public function startUrl(Site $site): string
    {
        $url = trim((string) ($site->url ?: $site->domain));

        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || empty($parts['host'])) {
            throw new RuntimeException('The site address is not valid.');
        }

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).'/';
    }

    // ===============================================================
    //  ۱. آماده‌سازی: robots، سایت‌مپ و بررسی‌های سطح سایت
    // ===============================================================

    protected function prepare(SeoAudit $audit): bool
    {
        $audit->update(['status' => SeoAudit::STATUS_CRAWLING]);
        $start = $this->fetch($audit->start_url);

        if (($start['error'] ?? null) === self::BLOCKED) {
            throw new RuntimeException('This site address could not be resolved or points to a private network; only public websites can be scanned.');
        }

        if ($start['status'] === 0) {
            throw new RuntimeException('The site did not open: '.($start['error'] ?? 'no response').'. If the site has a firewall or country restrictions, allow the Sevof bot.');
        }

        // اگر صفحه‌ی اصلی به میزبان دیگری (مثلاً www) می‌رود، همان مبدأ کراول است
        $origin = $this->origin($start['final_url']);
        $startUrl = $origin.'/';

        $checks = ['origin' => $origin, 'via' => $start['via'], 'start_ms' => $start['ms']];

        $robotsResponse = $this->fetch($origin.'/robots.txt', follow: true);
        $robotsBody = $robotsResponse['status'] === 200 && ! str_contains(strtolower($robotsResponse['headers']['content-type'] ?? ''), 'html')
            ? mb_substr($robotsResponse['body'], 0, 100000)
            : null;
        $checks['robots'] = $robotsBody;
        $robots = new RobotsTxt((string) $robotsBody, (string) config('seobot.audit.robots_token'));

        $sitemap = $this->sitemapUrls($origin, $robots->sitemaps, $audit->max_pages * 2);
        $sitemapUrls = $sitemap['urls'];
        $checks['sitemap_found'] = $sitemap['found'];
        $checks['sitemap_urls'] = count($sitemapUrls);
        if ($sitemap['error'] !== null) {
            $checks['sitemap_error'] = $sitemap['error'];
        }
        $checks = array_merge($checks, $this->siteLevelChecks($origin));
        $checks['wp'] = $this->wordpressStatus($audit);
        $checks['crawl_started_at'] = now()->timestamp;

        $audit->update(['start_url' => $startUrl, 'site_checks' => $checks]);
        $this->enqueue($audit, [$startUrl], 0);
        $this->enqueue($audit, $sitemapUrls, null, inSitemap: true);

        return true;
    }

    /** تنظیمات پایه‌ی وردپرس از افزونه (دیده شدن در گوگل، شعار، افزونه‌ی سئو، پیوندهای یکتا)؛ null یعنی در دسترس نیست. */
    protected function wordpressStatus(SeoAudit $audit): ?array
    {
        $site = $audit->site;
        $connection = $site ? $this->siteSeo->connection($site) : null;

        if (! $connection) {
            return null;
        }

        try {
            $status = $this->siteSeo->status($connection);

            // هر اسکن نسخه‌ی واقعی افزونه را هم ثبت می‌کند (به‌روزرسانی از داخل وردپرس)
            if (is_string($status['plugin_version'] ?? null) && $status['plugin_version'] !== '' && $status['plugin_version'] !== $connection->plugin_version) {
                $connection->update(['plugin_version' => mb_substr($status['plugin_version'], 0, 50)]);
            }

            return array_intersect_key($status, array_flip([
                'plugin_version', 'search_visible', 'blogname', 'tagline', 'tagline_is_default', 'home_url', 'permalink_structure',
                'seo_plugin', 'essentials_enabled', 'essentials_active', 'show_on_front', 'home', 'site_name', 'alternate_name',
                'has_site_icon', 'has_custom_logo', 'physical_robots_txt', 'sitemap_url', 'language', 'seo_config',
            ]));
        } catch (Throwable $e) {
            Log::warning('[SeoAudit] site-seo status failed', ['audit_id' => $audit->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** @return array<string, mixed> */
    protected function siteLevelChecks(string $origin): array
    {
        $checks = [];
        $host = (string) parse_url($origin, PHP_URL_HOST);

        $https = str_starts_with($origin, 'https://') ? ['status' => 200] : $this->fetch('https://'.$host.'/', follow: false);
        $checks['https'] = $https['status'] >= 200 && $https['status'] < 400;

        $http = $this->fetch('http://'.$host.'/', follow: false);
        $location = $http['headers']['location'] ?? '';
        $checks['http_redirects_to_https'] = $http['status'] >= 300 && $http['status'] < 400 && str_starts_with(strtolower(PageAnalyzer::absolute($location, 'http://'.$host.'/')), 'https://');
        $checks['http_serves_content'] = $http['status'] === 200;

        $alternate = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.'.$host;
        $other = $this->fetch(parse_url($origin, PHP_URL_SCHEME).'://'.$alternate.'/', follow: false);
        $checks['www_duplicate'] = $other['status'] === 200;

        $missing = $this->fetch($origin.'/sevof-check-'.Str::lower(Str::random(12)), follow: true);
        $checks['soft_404'] = $missing['status'] === 200;

        return $checks;
    }

    /**
     * سایت‌مپ افزونه‌های سئو (Rank Math، Yoast) با هر درخواست ساخته می‌شود و روی هاست ارزان،
     * مخصوصاً از سرور خارج از ایران، بیش از زمان عادی صفحه طول می‌کشد؛ پس مهلت جدا دارد و
     * «جواب نداد» با «وجود ندارد» یکی حساب نمی‌شود.
     *
     * @param  list<string>  $declared  سایت‌مپ‌های اعلام‌شده در robots.txt
     * @return array{found: bool|null, urls: list<string>, error: string|null} found=null یعنی سایت به موقع جواب نداد (نامعلوم)
     */
    protected function sitemapUrls(string $origin, array $declared, int $limit): array
    {
        $queue = $declared !== [] ? $declared : [$origin.'/sitemap_index.xml', $origin.'/sitemap.xml', $origin.'/wp-sitemap.xml'];
        $found = false;
        $unanswered = null;
        $urls = [];
        $seen = [];
        $fetches = 0;
        $deadline = microtime(true) + self::SITEMAP_BUDGET_SECONDS;

        while ($queue !== [] && count($urls) < $limit && $fetches < 10 && microtime(true) < $deadline) {
            $sitemap = array_shift($queue);

            if (isset($seen[$sitemap])) {
                continue;
            }

            $seen[$sitemap] = true;
            $fetches++;
            $response = $this->fetch($sitemap, follow: true, timeout: self::SITEMAP_TIMEOUT);
            $status = $response['status'];

            if ($status === 0 || $status === 429 || $status >= 500) {
                $unanswered ??= $status === 0 ? ($response['error'] ?? 'no response') : 'HTTP '.$status;

                continue;
            }

            if ($status !== 200 || ! str_contains($response['body'], '<')) {
                continue;
            }

            libxml_use_internal_errors(true);
            // BOM یا فاصله‌ی پیش از <?xml (از قالب یا افزونه‌ی خراب) XML را از نظر PHP نامعتبر می‌کند؛ گوگل آن را می‌خواند
            $xml = simplexml_load_string(ltrim($response['body'], "\xEF\xBB\xBF \t\r\n"), 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
            libxml_clear_errors();

            if ($xml === false) {
                continue;
            }

            $name = strtolower($xml->getName());

            if ($name === 'sitemapindex') {
                $found = true;
                foreach ($xml->children() as $child) {
                    $loc = trim((string) $child->loc);
                    if ($loc !== '') {
                        $queue[] = $loc;
                    }
                }
            } elseif ($name === 'urlset') {
                $found = true;
                foreach ($xml->children() as $child) {
                    $loc = trim((string) $child->loc);
                    if ($loc !== '' && PageAnalyzer::isInternal($loc, (string) parse_url($origin, PHP_URL_HOST))) {
                        $urls[] = PageAnalyzer::absolute($loc, $origin.'/');
                    }
                    if (count($urls) >= $limit) {
                        break;
                    }
                }
            }

            // بدون اعلام در robots، اولین سایت‌مپ پیدا شده کافی است
            if ($declared === [] && $found && $name === 'urlset' && $queue !== [] && ! str_contains($queue[0], '/sitemap')) {
                break;
            }
        }

        return [
            'found' => $found ? true : ($unanswered !== null ? null : false),
            'urls' => array_values(array_unique($urls)),
            'error' => $found ? null : $unanswered,
        ];
    }

    /** سایت‌مپ پویاست و کند ساخته می‌شود؛ مهلت هر درخواست و کل جست‌وجو (ثانیه) */
    protected const SITEMAP_TIMEOUT = 30;

    protected const SITEMAP_BUDGET_SECONDS = 120;

    /** @param  list<string>  $urls */
    protected function enqueue(SeoAudit $audit, array $urls, ?int $depth, bool $inSitemap = false): void
    {
        // سقف صف: بیشتر از سه برابر سقف صفحه‌ها به صف اضافه نمی‌شود
        $room = $audit->max_pages * 3 - SeoAuditPage::where('seo_audit_id', $audit->id)->count();
        $now = now();
        $rows = [];

        foreach (array_unique($urls) as $url) {
            if (mb_strlen($url) > 2000 || ! PageAnalyzer::crawlable($url)) {
                continue;
            }

            $rows[self::hash($url)] = [
                'seo_audit_id' => $audit->id,
                'url' => $url,
                'url_hash' => self::hash($url),
                'depth' => $depth,
                'in_sitemap' => $inSitemap,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows === []) {
            return;
        }

        $hashes = array_keys($rows);
        $existing = SeoAuditPage::where('seo_audit_id', $audit->id)->whereIn('url_hash', $hashes)->get(['id', 'url_hash', 'depth', 'in_sitemap'])->keyBy('url_hash');

        foreach ($existing as $hash => $page) {
            $changes = [];
            if ($depth !== null && ($page->depth === null || $page->depth > $depth)) {
                $changes['depth'] = $depth;
            }
            if ($inSitemap && ! $page->in_sitemap) {
                $changes['in_sitemap'] = true;
            }
            if ($changes !== []) {
                SeoAuditPage::whereKey($page->id)->update($changes);
            }
            unset($rows[$hash]);
        }

        foreach (array_chunk(array_slice(array_values($rows), 0, max(0, $room)), 200) as $chunk) {
            SeoAuditPage::insertOrIgnore($chunk);
        }
    }

    // ===============================================================
    //  ۲. کراول صفحه‌ها
    // ===============================================================

    protected function crawlBatch(SeoAudit $audit): bool
    {
        $checks = (array) $audit->site_checks;
        $robots = new RobotsTxt((string) ($checks['robots'] ?? ''), (string) config('seobot.audit.robots_token'));
        $delayMs = (int) max((int) config('seobot.audit.delay_ms', 300), min((float) config('seobot.audit.max_crawl_delay', 5), (float) $robots->crawlDelay) * 1000);
        // a site that asks for Crawl-delay is crawled one page at a time; others several pages at once
        $concurrency = $robots->crawlDelay ? 1 : max(1, (int) config('seobot.audit.concurrency', 4));
        $origin = (string) ($checks['origin'] ?? rtrim($audit->start_url, '/'));
        $host = (string) parse_url($origin, PHP_URL_HOST);
        // اسکن‌هایی که پیش از این نسخه شروع شده‌اند crawl_started_at ندارند؛ زمان شروع خود اسکن ملاک است
        $deadline = (int) ($checks['crawl_started_at'] ?? $audit->started_at?->timestamp ?? now()->timestamp) + 60 * self::crawlMinutes($audit->max_pages);
        $startedAt = microtime(true);
        $stop = null;
        $wallStreak = 0;

        while (microtime(true) - $startedAt < (int) config('seobot.audit.batch_seconds', 150)) {
            // کاربر «توقف» زد (stop): همین‌جا کنار می‌کشد؛ Job بعدی تحلیل را انجام می‌دهد
            if (SeoAudit::whereKey($audit->id)->value('status') !== SeoAudit::STATUS_CRAWLING) {
                return true;
            }

            if ($audit->pages_crawled >= $audit->max_pages) {
                break;
            }

            // کاربر منتظر است: بعد از سقف زمان، با همین صفحه‌های خوانده‌شده تحلیل می‌شود
            if (time() >= $deadline) {
                $stop = 'time_limit';
                break;
            }

            // چند صفحه‌ی پشت‌سرهم بی‌پاسخ یعنی سایت (یا فایروالش) دیگر ما را نمی‌پذیرد؛ ادامه فقط وقت تلف می‌کند
            if (($audit->summary['live']['fail_streak'] ?? 0) >= (int) config('seobot.audit.fail_streak_stop', 12)) {
                $stop = 'unresponsive';
                break;
            }

            $pages = SeoAuditPage::where('seo_audit_id', $audit->id)
                ->whereNull('fetched_at')
                ->orderByRaw('depth is null')
                ->orderBy('depth')
                ->orderBy('id')
                ->limit(min($concurrency, $audit->max_pages - $audit->pages_crawled))
                ->get();

            if ($pages->isEmpty()) {
                break;
            }

            $allowed = [];
            foreach ($pages as $page) {
                if ($robots->allows($page->url)) {
                    $allowed[] = $page;
                } else {
                    $page->update(['fetched_at' => now(), 'data' => ['robots_blocked' => true]]);
                }
            }

            if ($allowed === []) {
                continue;
            }

            $responses = $this->fetchMany(array_map(fn (SeoAuditPage $p) => $p->url, $allowed));
            $walled = false;

            // هاستی که بعد از رفع‌ها زیر بار است گاهی ۱۲ ثانیه جواب نمی‌دهد (akoarch.com)؛ یک بار دیگر با مهلت بیشتر،
            // وگرنه صفحه‌ی سالم «باز نشد» ثبت می‌شود و نمره‌ی اسکن بعد از رفع پایین می‌آید
            foreach ($allowed as $i => $page) {
                if (($responses[$i]['status'] ?? 0) === 0 && str_contains((string) ($responses[$i]['error'] ?? ''), 'timed out')) {
                    $responses[$i] = $this->fetch($page->url, timeout: (int) config('seobot.audit.retry_timeout', 25));
                }
            }

            foreach ($allowed as $i => $page) {
                // صفحه‌ی موقت ضدربات/محدودیت نرخ («Redirecting...» با کد ۲۰۰) صفحه‌ی واقعی نیست و تحلیلش ایراد کاذب
                // (بدون H1، عنوان، توضیحات) می‌سازد؛ خوانده‌نشده می‌ماند تا بعد از مکث دوباره امتحان شود
                if (self::isBotWall($responses[$i])) {
                    $walled = true;

                    continue;
                }

                $this->crawlPage($audit, $page, $host, $origin, $responses[$i]);
                $audit->increment('pages_crawled');
            }

            $wallStreak = $walled ? $wallStreak + 1 : 0;

            // سایت بعد از چند مکث هم فقط همان صفحه‌ی موقت را می‌دهد: با صفحه‌های واقعیِ خوانده‌شده تحلیل می‌شود
            if ($wallStreak >= self::BOT_WALL_STOP) {
                $stop = 'blocked';
                break;
            }

            usleep(($walled ? self::BOT_WALL_PAUSE_MS : $delayMs) * 1000);
        }

        // هیچ صفحه‌ی واقعی‌ای خوانده نشد: نمره‌ی ساختگی نمی‌دهیم، علت و راه‌حل را می‌گوییم
        if ($stop === 'blocked' && $audit->pages_crawled === 0) {
            $audit->update(['status' => SeoAudit::STATUS_FAILED, 'error' => self::BOT_WALL_ERROR, 'finished_at' => now()]);

            return false;
        }

        $remaining = $stop === null
            && $audit->pages_crawled < $audit->max_pages
            && SeoAuditPage::where('seo_audit_id', $audit->id)->whereNull('fetched_at')->exists();

        if (! $remaining) {
            $audit->update(['status' => SeoAudit::STATUS_ANALYZING, 'site_checks' => $checks + ($stop ? ['crawl_stopped' => $stop] : [])]);
        }

        return true;
    }

    /**
     * چند صفحه هم‌زمان (اولین درخواست هر کدام موازی؛ ریدایرکت‌ها مثل fetch دستی دنبال می‌شوند).
     *
     * @param  list<string>  $urls
     * @return list<array> به همان ترتیب آدرس‌ها، هم‌شکل خروجی fetch
     */
    protected function fetchMany(array $urls): array
    {
        if (count($urls) === 1) {
            return array_map(fn (string $url) => $this->fetch($url), $urls);
        }

        $results = [];
        $pins = [];
        foreach ($urls as $i => $url) {
            $pin = PublicUrl::pin($url);
            $pin === null ? $results[$i] = self::blocked($url, []) : $pins[$i] = $pin;
        }

        $timeout = (int) config('seobot.audit.timeout', 12);
        $responses = $pins === [] ? [] : Http::pool(fn (Pool $pool) => array_map(
            fn (int $i) => $pool->as((string) $i)->withHeaders($this->headersFor($urls[$i]))
                ->withOptions(['verify' => false, 'allow_redirects' => false, 'curl' => $pins[$i]])
                ->connectTimeout((int) config('seobot.audit.connect_timeout', 6))->timeout($timeout)->get($urls[$i]),
            array_keys($pins),
        ));

        foreach (array_keys($pins) as $i) {
            $response = $responses[(string) $i] ?? null;

            if (! $response instanceof Response) {
                $results[$i] = ['status' => 0, 'headers' => [], 'body' => '', 'final_url' => $urls[$i], 'redirects' => [], 'ms' => $timeout * 1000, 'via' => 'direct',
                    'error' => Str::limit($response instanceof Throwable ? $response->getMessage() : 'no response', 200)];

                continue;
            }

            $headers = array_change_key_case(array_map(fn ($values) => implode(', ', (array) $values), $response->headers()), CASE_LOWER);
            $status = $response->status();
            $setCookie = $this->rememberCookies($urls[$i], $response);

            if ($status >= 300 && $status < 400 && ! empty($headers['location'])) {
                $location = PageAnalyzer::absolute(explode(', ', $headers['location'])[0], $urls[$i]);

                // دیوار ضدربات: همان آدرس، این بار با کوکی؛ ریدایرکت واقعی حساب نمی‌شود
                if ($setCookie && $location === $urls[$i]) {
                    $results[$i] = $this->fetch($urls[$i]);

                    continue;
                }

                // مقصد ریدایرکت مثل fetch (با همان بررسی شبکه‌ی داخلی و تشخیص حلقه) دنبال می‌شود
                $next = $this->fetch($location);
                $next['redirects'] = array_merge([['url' => $urls[$i], 'status' => $status]], $next['redirects']);
                $results[$i] = $next;

                continue;
            }

            $results[$i] = ['status' => $status, 'headers' => $headers, 'body' => $response->body(), 'final_url' => $urls[$i], 'redirects' => [],
                'ms' => (int) round(((float) ($response->handlerStats()['total_time'] ?? 0)) * 1000), 'via' => 'direct'];
        }

        ksort($results);

        return array_values($results);
    }

    /**
     * پاسخ ۲۰۰ِ کوچکی که به‌جای صفحه‌ی واقعی آمده: صفحه‌ی «Redirecting... / Just a moment» فایروال یا محدودیت نرخ،
     * یا چالش جاوااسکریپتی که کوکی می‌سازد و صفحه را دوباره بار می‌کند.
     */
    public static function isBotWall(array $response): bool
    {
        // 418/429: هاست موقتاً اسکنر را محدود کرده (parstajhizat.ir بعد از چند ده رفع پشت‌سرهم)؛ صفحه خراب نیست
        // و ثبتش به‌عنوان ایراد 4xx، نمره‌ی اسکنِ بعد از رفع را پایین می‌آورد
        if (in_array($response['status'] ?? 0, [418, 429], true)) {
            return true;
        }

        $body = (string) ($response['body'] ?? '');

        if (($response['status'] ?? 0) !== 200 || $body === '' || strlen($body) > self::BOT_WALL_MAX_BYTES) {
            return false;
        }

        if (preg_match('~<title[^>]*>\s*(redirecting|just a moment|please wait|one moment|checking your browser|attention required|security check|ddos protection)[\s.…!]*</title>~i', $body)) {
            return true;
        }

        return stripos($body, 'document.cookie') !== false
            && preg_match('~location\.(reload|replace|href)~i', $body)
            && ! preg_match('~<h[1-6][\s>]~i', $body);
    }

    /** سربرگ‌های درخواست به یک آدرس، با کوکی‌هایی که همان میزبان قبلاً داده است. */
    protected function headersFor(string $url): array
    {
        $cookies = $this->cookies[strtolower((string) parse_url($url, PHP_URL_HOST))] ?? [];

        return self::requestHeaders() + ($cookies === [] ? [] : ['Cookie' => implode('; ', array_map(fn ($name, $value) => $name.'='.$value, array_keys($cookies), $cookies))]);
    }

    /** کوکی‌های پاسخ را برای همان میزبان نگه می‌دارد؛ true یعنی پاسخ کوکی داده است. */
    protected function rememberCookies(string $url, Response $response): bool
    {
        $lines = $response->toPsrResponse()->getHeader('Set-Cookie');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode('=', trim(explode(';', $line, 2)[0]), 2), 2, null);
            // سقف اندازه: سایت نمی‌تواند حافظه‌ی اسکنر را با کوکی پر کند
            if ($name !== '' && $value !== null && strlen($value) <= 4096 && (isset($this->cookies[$host][$name]) || count($this->cookies[$host] ?? []) < 30)) {
                $this->cookies[$host][$name] = $value;
            }
        }

        return $lines !== [];
    }

    protected static function requestHeaders(): array
    {
        return [
            'User-Agent' => (string) config('seobot.audit.user_agent'),
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language' => 'fa-IR,fa;q=0.9,en;q=0.8',
        ];
    }

    protected function crawlPage(SeoAudit $audit, SeoAuditPage $page, string $host, string $origin, ?array $response = null): void
    {
        $response ??= $this->fetch($page->url, follow: true);
        $contentType = strtolower($response['headers']['content-type'] ?? '');
        $finalInternal = PageAnalyzer::isInternal($response['final_url'], $host);
        $isHtml = str_contains($contentType, 'text/html') || str_contains($contentType, 'application/xhtml');
        $data = null;
        // شمارش زنده‌ی ایرادهای همین صفحه برای نمایش حین اسکن (تحلیل کامل در پایان انجام می‌شود)
        $live = ['error' => 0, 'warning' => 0, 'notice' => 0];

        if ($response['status'] === 200 && $isHtml && $finalInternal) {
            $data = $this->analyzer->analyze($response['final_url'], $response['body'], $response['headers']);
            $crawlable = array_values(array_filter($data['internal_links'], [PageAnalyzer::class, 'crawlable']));
            $this->enqueue($audit, $crawlable, ($page->depth ?? 0) + 1);
            $isHome = PageAnalyzer::comparable($response['final_url']) === PageAnalyzer::comparable($origin.'/');
            foreach (array_keys($this->analyzer->issues($response['final_url'], $data, strlen($response['body']), $response['ms'], $isHome)) as $code) {
                $live[IssueCatalog::severity($code)]++;
            }
            $data['live'] = $live;
        } elseif (in_array($response['error'] ?? null, ['redirect loop', 'too many redirects'], true)) {
            $data = ['redirect_loop' => true];
            $live['error']++;
        } elseif ($response['status'] === 0) {
            $data = ['error' => $response['error'] ?? null];
            $live['error']++;
        } elseif ($response['status'] >= 400) {
            $live['error']++;
        }

        $summary = (array) $audit->summary;
        foreach ($live as $severity => $count) {
            $summary['live'][$severity] = ($summary['live'][$severity] ?? 0) + $count;
        }
        $summary['live']['ms'] = ($summary['live']['ms'] ?? 0) + $response['ms'];
        // صفحه‌ی بی‌پاسخ (کندی یا قطعی) «خراب» نیست؛ جدا شمرده می‌شود و رشته‌ی پشت‌سرهم‌شان خزش را متوقف می‌کند
        $summary['live']['broken'] = ($summary['live']['broken'] ?? 0) + ($response['status'] >= 400 ? 1 : 0);
        $summary['live']['timeouts'] = ($summary['live']['timeouts'] ?? 0) + ($response['status'] === 0 ? 1 : 0);
        $summary['live']['fail_streak'] = $response['status'] === 0 ? ($summary['live']['fail_streak'] ?? 0) + 1 : 0;
        $summary['live']['redirects'] = ($summary['live']['redirects'] ?? 0) + ($response['redirects'] !== [] ? 1 : 0);
        $audit->update(['summary' => $summary]);

        $page->update([
            'status_code' => $response['status'],
            'final_url' => $response['final_url'],
            'redirects' => $response['redirects'] ?: null,
            'content_type' => Str::limit($contentType, 115, ''),
            'load_ms' => $response['ms'],
            'size_bytes' => strlen($response['body']),
            'title' => isset($data['title']) ? Str::limit((string) $data['title'], 990, '') : null,
            'data' => $data,
            'fetched_at' => now(),
        ]);
    }

    // ===============================================================
    //  ۳. تصاویر، لینک‌های خارجی و تحلیل نهایی
    // ===============================================================

    protected function analyzeBatch(SeoAudit $audit): bool
    {
        $cacheKey = 'seo-audit:'.$audit->id.':resources';
        $resources = Cache::get($cacheKey, ['images' => [], 'external' => []]);
        $pages = SeoAuditPage::where('seo_audit_id', $audit->id)->whereNotNull('fetched_at')->where('status_code', 200)->get(['id', 'data']);
        $images = [];
        $external = [];

        foreach ($pages as $page) {
            foreach ((array) ($page->data['images'] ?? []) as $image) {
                if (! $image['tiny']) {
                    $images[$image['src']] = true;
                }
            }
            foreach ((array) ($page->data['external_links'] ?? []) as $link) {
                $external[$link] = true;
            }
        }

        // سقف به اندازه‌ی اسکن: اسکن سریع ۲۰صفحه‌ای ۳۰۰ تصویر را بررسی نمی‌کند
        $maxImages = min((int) config('seobot.audit.max_images', 300), max(40, $audit->max_pages * 6));
        $maxExternal = min((int) config('seobot.audit.max_external_links', 200), max(20, $audit->max_pages * 4));
        // اسکنی که زودتر تمام شد (توقف کاربر، سایت بی‌پاسخ، سقف زمان): کاربر منتظر نتیجه است، نه بررسی صدها تصویر
        if (! empty($audit->site_checks['crawl_stopped'])) {
            [$maxImages, $maxExternal] = [min($maxImages, 40), min($maxExternal, 20)];
        }
        $todoImages = array_slice(array_diff(array_keys($images), array_keys($resources['images'])), 0, max(0, $maxImages - count($resources['images'])));
        $todoExternal = array_slice(array_diff(array_keys($external), array_keys($resources['external'])), 0, max(0, $maxExternal - count($resources['external'])));
        $startedAt = microtime(true);
        $totals = ['images_total' => count($resources['images']) + count($todoImages), 'external_total' => count($resources['external']) + count($todoExternal)];
        $progress = function () use ($audit, &$resources, $totals) {
            $summary = (array) $audit->summary;
            $summary['live'] = array_merge((array) ($summary['live'] ?? []), $totals, ['images_checked' => count($resources['images']), 'external_checked' => count($resources['external'])]);
            $audit->update(['summary' => $summary]);
        };
        $progress();

        foreach (array_chunk($todoImages, 8) as $chunk) {
            $resources['images'] += $this->checkImages($chunk);
            Cache::put($cacheKey, $resources, now()->addDay());
            $progress();
            if (microtime(true) - $startedAt > (int) config('seobot.audit.batch_seconds', 150)) {
                return true;
            }
        }

        foreach (array_chunk($todoExternal, 10) as $chunk) {
            $resources['external'] += $this->checkExternal($chunk);
            Cache::put($cacheKey, $resources, now()->addDay());
            $progress();
            if (microtime(true) - $startedAt > (int) config('seobot.audit.batch_seconds', 150)) {
                return true;
            }
        }

        $this->finalize($audit, $resources);
        Cache::forget($cacheKey);

        return false;
    }

    /**
     * @param  list<string>  $urls
     * @return array<string, array{status:int, bytes:?int, type:string, width:?int, height:?int}>
     */
    protected function checkImages(array $urls): array
    {
        // خطای اتصال یا آدرس غیرعمومی قطعی نیست؛ «خراب» حساب نمی‌شود
        $unknown = ['status' => 0, 'bytes' => null, 'type' => '', 'width' => null, 'height' => null];
        [$pins, $results] = self::pins($urls, $unknown);

        // فقط ابتدای فایل (برای ابعاد) خوانده می‌شود؛ حجم از هدرها. سرورِ بی‌اعتنا به Range هم
        // کل فایل را در php://temp (دیسک، نه حافظه) می‌ریزد، پس عکس ۲۰۰ مگابایتی worker را نمی‌کُشد.
        $responses = $pins === [] ? [] : Http::pool(fn (Pool $pool) => array_map(
            fn (string $url) => $pool->as($url)
                ->withHeaders(['User-Agent' => (string) config('seobot.audit.user_agent'), 'Range' => 'bytes=0-'.(self::IMAGE_HEAD_BYTES - 1)])
                ->withOptions(['verify' => false, 'allow_redirects' => false, 'curl' => $pins[$url]])
                ->connectTimeout(6)->timeout(15)->get($url),
            array_keys($pins),
        ));

        foreach (array_keys($pins) as $url) {
            $response = $responses[$url] ?? null;

            // ‏416 یعنی سرور Range را نپذیرفت، نه اینکه تصویر خراب است
            if (! $response instanceof Response || $response->status() === 416) {
                $results[$url] = $unknown;

                continue;
            }

            $ok = $response->successful();
            $body = $ok ? $response->toPsrResponse()->getBody() : null;
            $body?->rewind();
            $head = $body ? $body->read(self::IMAGE_HEAD_BYTES) : '';
            $size = $head !== '' ? @getimagesizefromstring($head) : false;

            $results[$url] = [
                'status' => $response->status(),
                'bytes' => $ok ? self::totalBytes($response, $body?->getSize()) : null,
                'type' => strtolower((string) ($size['mime'] ?? $response->header('Content-Type'))),
                'width' => $size[0] ?? null,
                'height' => $size[1] ?? null,
            ];
        }

        return $results;
    }

    /** اندازه‌ی کامل فایل: از Content-Range (پاسخ ۲۰۶)، وگرنه Content-Length یا اندازه‌ی دریافت‌شده. */
    protected static function totalBytes(Response $response, ?int $received): ?int
    {
        if (preg_match('#/(\d+)\s*$#', (string) $response->header('Content-Range'), $m)) {
            return (int) $m[1];
        }

        $length = $response->header('Content-Length');

        return $response->status() === 200 && ctype_digit((string) $length) ? (int) $length : $received;
    }

    /**
     * @param  list<string>  $urls
     * @return array<string, int> کد وضعیت (۰ = نامعلوم)
     */
    protected function checkExternal(array $urls): array
    {
        [$pins, $results] = self::pins($urls, 0);

        // ریدایرکت‌ها دنبال نمی‌شوند تا مقصدشان بدون بررسی به شبکه‌ی داخلی نرسد؛ ۳xx خراب حساب نمی‌شود
        $responses = $pins === [] ? [] : Http::pool(fn (Pool $pool) => array_map(
            fn (string $url) => $pool->as($url)->withHeaders(['User-Agent' => (string) config('seobot.audit.user_agent')])
                ->withOptions(['verify' => false, 'allow_redirects' => false, 'curl' => $pins[$url]])->connectTimeout(6)->timeout(12)->get($url),
            array_keys($pins),
        ));

        foreach (array_keys($pins) as $url) {
            $response = $responses[$url] ?? null;
            $results[$url] = $response instanceof Response ? $response->status() : 0;
        }

        return $results;
    }

    /**
     * آدرس‌های عمومی با IP قفل‌شده؛ بقیه همان‌جا «نامعلوم» می‌گیرند و درخواست نمی‌شوند.
     *
     * @param  list<string>  $urls
     * @return array{0: array<string, array>, 1: array<string, mixed>}
     */
    protected static function pins(array $urls, mixed $unknown): array
    {
        $pins = [];
        $results = [];

        foreach ($urls as $url) {
            $pin = PublicUrl::pin($url);
            $pin === null ? $results[$url] = $unknown : $pins[$url] = $pin;
        }

        return [$pins, $results];
    }

    protected function finalize(SeoAudit $audit, array $resources): void
    {
        $pages = SeoAuditPage::where('seo_audit_id', $audit->id)->whereNotNull('fetched_at')->get();
        $checks = (array) $audit->site_checks;
        $origin = (string) ($checks['origin'] ?? rtrim($audit->start_url, '/'));
        $homeKey = PageAnalyzer::comparable($origin.'/');
        $fetched = $pages->filter(fn (SeoAuditPage $p) => ! ($p->data['robots_blocked'] ?? false));

        // آدرس (و آدرس نهایی بعد از ریدایرکت) ← صفحه
        $byKey = [];
        foreach ($fetched as $page) {
            $byKey[PageAnalyzer::comparable($page->url)] = $page;
        }

        // لینک‌های ورودی و صفحه‌هایی که لینک داده‌اند
        $inlinks = [];
        $referrers = [];
        foreach ($fetched as $page) {
            if (! $page->isHtmlOk()) {
                continue;
            }
            $self = PageAnalyzer::comparable($page->final_url ?? $page->url);
            foreach (array_unique(array_map([PageAnalyzer::class, 'comparable'], $page->data['internal_links'])) as $target) {
                if ($target === $self) {
                    continue;
                }
                $inlinks[$target] = ($inlinks[$target] ?? 0) + 1;
                if (count($referrers[$target] ?? []) < 10) {
                    $referrers[$target][] = $page->url;
                }
            }
        }

        $issues = [];
        $add = function (?SeoAuditPage $page, string $code, array $details = []) use (&$issues) {
            $issues[] = ['page' => $page, 'code' => $code, 'details' => $details];
        };

        $titles = [];
        $descriptions = [];
        $texts = [];

        // همان صفحه دو بار در اسکن (http و https، با و بدون www): محتوا فقط یک بار، از نسخه‌ی بدون ریدایرکت، بررسی می‌شود؛
        // وگرنه صفحه «عنوان و توضیح تکراری» با خودش می‌گیرد و همه‌ی ایرادهایش دو بار شمرده می‌شوند
        $primary = [];
        foreach ($fetched as $page) {
            $same = PageAnalyzer::comparable($page->final_url ?? $page->url);
            if (! isset($primary[$same]) || (empty($page->redirects) && ! empty($primary[$same]->redirects))) {
                $primary[$same] = $page;
            }
        }

        foreach ($fetched as $page) {
            $key = PageAnalyzer::comparable($page->url);
            $finalKey = PageAnalyzer::comparable($page->final_url ?? $page->url);
            $page->inlinks = $inlinks[$key] ?? 0;
            $refs = $referrers[$key] ?? [];
            $redirects = (array) $page->redirects;

            if ($page->status_code === 0 && ! ($page->data['redirect_loop'] ?? false)) {
                $add($page, 'page_unreachable', ['error' => $page->data['error'] ?? null, 'linked_from' => $refs]);
            } elseif ($page->status_code >= 500) {
                $add($page, 'page_5xx', ['status' => $page->status_code, 'linked_from' => $refs]);
            } elseif ($page->status_code >= 400) {
                $add($page, 'page_4xx', ['status' => $page->status_code, 'linked_from' => $refs]);
            }

            if ($redirects !== []) {
                if (in_array($finalKey, array_map(fn ($r) => PageAnalyzer::comparable($r['url']), array_slice($redirects, 1)), true) || ($page->data['redirect_loop'] ?? false)) {
                    $add($page, 'redirect_loop', ['chain' => $redirects]);
                } elseif (count($redirects) > 1) {
                    $add($page, 'redirect_chain', ['chain' => $redirects, 'final_url' => $page->final_url]);
                }
                if ($refs !== []) {
                    $add($page, 'internal_redirect_link', ['final_url' => $page->final_url, 'linked_from' => $refs]);
                }
            }

            // صفحه‌ی بی‌پاسخ همین بالا «باز نشد» گرفته؛ ایراد نقشه‌ی سایت جدا نیست و دو بار جریمه نمی‌شود
            if ($page->in_sitemap && ($redirects !== [] || ! in_array($page->status_code, [0, 200], true))) {
                $add($page, 'sitemap_bad_url', ['status' => $page->status_code, 'final_url' => $page->final_url]);
            }

            if (! $page->isHtmlOk() || ($primary[$finalKey] ?? $page) !== $page) {
                continue;
            }

            $data = $page->data;
            $isHome = $finalKey === $homeKey;

            $paginated = PageAnalyzer::isPaginated($page->final_url ?? $page->url)
                // canonical به صفحه‌ی دیگر (مثل فیلتر /shop/?jsf=...): گوگل خودِ این آدرس را ایندکس نمی‌کند
                || (count($data['canonicals'] ?? []) === 1 && PageAnalyzer::comparable($data['canonicals'][0]) !== $finalKey);

            foreach ($this->analyzer->issues($page->final_url ?? $page->url, $data, (int) $page->size_bytes, (int) $page->load_ms, $isHome) as $code => $details) {
                // صفحه‌ی ۲ به بعدِ فهرست‌ها: توضیح و طول متن از صفحه‌ی اول می‌آید، ایراد جدا حساب نمی‌شود
                if ($paginated && in_array($code, ['meta_desc_missing', 'meta_desc_short', 'meta_desc_long', 'thin_content', 'title_short'], true)) {
                    continue;
                }
                $add($page, $code, $details);
            }

            $noindex = PageAnalyzer::isNoindex($data);
            if ($noindex && $page->in_sitemap) {
                $add($page, 'noindex_in_sitemap');
            }

            $canonical = $data['canonicals'][0] ?? null;
            if ($canonical && count($data['canonicals']) === 1) {
                $target = $byKey[PageAnalyzer::comparable($canonical)] ?? null;
                if ($target && ($target->status_code !== 200 || ! empty($target->redirects))) {
                    $add($page, 'canonical_broken', ['canonical' => $canonical, 'status' => $target->status_code]);
                }
            }

            // تکراری‌ها فقط بین صفحه‌های ایندکس‌شدنی که canonical شان خودشان است
            $selfCanonical = ! $canonical || PageAnalyzer::comparable($canonical) === $finalKey;
            if (! $noindex && $selfCanonical && ! $paginated) {
                if (! empty($data['title'])) {
                    $titles[mb_strtolower($data['title'])][] = $page;
                }
                if (! empty($data['meta_description'])) {
                    $descriptions[mb_strtolower($data['meta_description'])][] = $page;
                }
                if (! empty($data['text_hash'])) {
                    $texts[$data['text_hash']][] = $page;
                }
            }

            if (! $isHome) {
                if ($page->depth !== null && $page->depth > self::DEEP_LEVEL) {
                    $add($page, 'deep_page', ['depth' => $page->depth]);
                }
                if ($page->inlinks === 0 && $page->in_sitemap) {
                    $add($page, 'orphan_page');
                } elseif ($page->inlinks === 1) {
                    $add($page, 'few_inlinks', ['linked_from' => $refs]);
                }
            }

            $this->imageIssues($page, $resources['images'], $add);

            $broken = array_values(array_filter((array) ($data['external_links'] ?? []), fn ($link) => in_array($resources['external'][$link] ?? 0, [404, 410], true)));
            if ($broken !== []) {
                $add($page, 'broken_external_link', ['links' => $broken]);
            }
        }

        foreach (['title_duplicate' => $titles, 'meta_desc_duplicate' => $descriptions, 'duplicate_content' => $texts] as $code => $groups) {
            foreach ($groups as $value => $group) {
                if (count($group) < 2) {
                    continue;
                }
                foreach ($group as $page) {
                    $others = array_values(array_filter(array_map(fn ($p) => $p->url, $group), fn ($u) => $u !== $page->url));
                    $add($page, $code, ['value' => $code === 'duplicate_content' ? null : $page->data[$code === 'title_duplicate' ? 'title' : 'meta_description'], 'same_as' => array_slice($others, 0, 10), 'count' => count($group)]);
                }
            }
        }

        // چیزی که از قالب روی همه‌ی صفحه‌هاست یک ایراد سایت است، نه صدها ایراد صفحه؛ تصویر و عنوان فقط بدون افزونه‌ی وردپرس (میکسین و…)
        $issues = $this->collapseTemplateIssues($issues, $byKey[$homeKey] ?? null, $fetched->filter->isHtmlOk()->count(), empty($checks['wp']));

        // ─── سطح سایت ───
        $robots = $checks['robots'] ?? null;
        if ($robots === null) {
            $add(null, 'site_robots_missing');
        } elseif ((new RobotsTxt($robots, (string) config('seobot.audit.robots_token')))->blocksEverything()) {
            $add(null, 'site_robots_blocks_all');
        }
        // سرور کند یا بی‌پاسخ: برای گوگل هم همین‌قدر کند است و بزرگ‌ترین ایراد سایت حساب می‌شود
        $htmlOk = $fetched->filter->isHtmlOk();
        $avgMs = (int) round((float) $htmlOk->avg('load_ms'));
        $unreachable = $fetched->where('status_code', 0)->count();
        if ($avgMs > self::SLOW_SERVER_MS || ($unreachable >= 3 && $unreachable >= 0.2 * max(1, $fetched->count())) || ($checks['crawl_stopped'] ?? null) === 'unresponsive') {
            $add(null, 'site_slow_server', ['avg_ms' => $avgMs, 'unreachable' => $unreachable, 'stopped' => $checks['crawl_stopped'] ?? null, 'via' => $checks['via'] ?? 'direct']);
        }

        // null یعنی سایت به موقع جواب نداد؛ «سایت‌مپ ندارد» فقط وقتی گفته می‌شود که واقعاً نیست
        if (($checks['sitemap_found'] ?? null) === false) {
            $add(null, 'site_sitemap_missing');
        }
        if (($checks['redirect_checks'] ?? null) !== 'unknown') {
            if (! ($checks['https'] ?? true)) {
                $add(null, 'site_no_https');
            } elseif ($checks['http_serves_content'] ?? false) {
                $add(null, 'site_http_not_redirected');
            }
            if ($checks['www_duplicate'] ?? false) {
                $add(null, 'site_www_duplicate');
            }
            if ($checks['soft_404'] ?? false) {
                $add(null, 'site_soft_404');
            }
        }
        $home = $byKey[$homeKey] ?? null;
        if ($home && $home->isHtmlOk() && array_intersect(['Organization', 'WebSite', 'LocalBusiness', 'Store', 'OnlineStore', 'Corporation', 'Person'], $home->data['schema']['types'] ?? []) === []) {
            $add($home, 'schema_org_missing');
        }
        foreach ($this->basicIssues($home, (array) ($checks['wp'] ?? []), $origin) as $code => $details) {
            $add($code === 'home_title_weak' ? $home : null, $code, $details);
        }

        // فهرست کامل لینک‌ها فقط برای همین تحلیل لازم بود (منوی بزرگ = صدها لینک در هر صفحه، برای ۵ اسکن هر سایت)
        foreach ($fetched as $page) {
            $changes = $page->isDirty('inlinks') ? ['inlinks' => $page->inlinks] : [];
            $data = (array) $page->data;

            if (isset($data['internal_links']) || isset($data['external_links'])) {
                unset($data['internal_links'], $data['external_links']);
                $changes['data'] = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            }

            if ($changes !== []) {
                SeoAuditPage::whereKey($page->id)->update($changes);
            }
        }

        $now = now();
        $rows = array_map(fn (array $issue) => [
            'seo_audit_id' => $audit->id,
            'seo_audit_page_id' => $issue['page']?->id,
            'code' => $issue['code'],
            'category' => IssueCatalog::category($issue['code']),
            'severity' => IssueCatalog::severity($issue['code']),
            'details' => json_encode($issue['details'] ?: null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'created_at' => $now,
            'updated_at' => $now,
        ], $issues);

        SeoAuditIssue::where('seo_audit_id', $audit->id)->delete();
        foreach (array_chunk($rows, 300) as $chunk) {
            SeoAuditIssue::insert($chunk);
        }

        [$score, $summary] = $this->score($issues, $fetched->count());
        $audit->update([
            'status' => SeoAudit::STATUS_DONE,
            'score' => $score,
            'summary' => $summary + [
                'pages' => $fetched->count(),
                'robots_blocked' => $pages->count() - $fetched->count(),
                'html_pages' => $fetched->filter->isHtmlOk()->count(),
                'broken_pages' => $fetched->filter(fn ($p) => $p->status_code >= 400)->count(),
                'unreachable_pages' => $fetched->where('status_code', 0)->count(),
                'crawl_stopped' => $checks['crawl_stopped'] ?? null,
                'sitemap_urls' => $checks['sitemap_urls'] ?? null,
                'redirected_pages' => $fetched->filter(fn ($p) => ! empty($p->redirects))->count(),
                'avg_ms' => $avgMs,
                'images_checked' => count($resources['images']),
                'external_checked' => count($resources['external']),
                'indexable_pages' => $fetched->filter(fn ($p) => $p->isHtmlOk() && ! PageAnalyzer::isNoindex($p->data))->count(),
            ],
            'finished_at' => now(),
            'error' => null,
        ]);
    }

    /**
     * پایه‌ای‌ترین ایرادها؛ همان‌هایی که باعث می‌شوند حتی اسم سایت در گوگل پیدا نشود.
     * از صفحه‌ی اصلی کراول‌شده و (اگر افزونه‌ی Sevof ۱.۱۰ به بعد وصل است) از تنظیمات خود وردپرس.
     *
     * @return array<string, array>
     */
    public function basicIssues(?SeoAuditPage $home, array $wp, string $origin): array
    {
        $issues = [];
        $data = $home && $home->isHtmlOk() ? (array) $home->data : null;
        $homeNoindex = $data && PageAnalyzer::isNoindex($data);

        if (($wp['search_visible'] ?? true) === false || $homeNoindex) {
            $issues['site_search_hidden'] = ['wordpress_setting' => ($wp['search_visible'] ?? null) === false, 'home_noindex' => $homeNoindex];
        }

        $defaults = ['Just another WordPress site', 'یک سایت دیگر با وردپرس', 'یک سایت وردپرسی دیگر'];
        $homeText = $data ? ($data['title'] ?? '').' '.($data['meta_description'] ?? '') : '';
        $defaultInPage = array_filter($defaults, fn ($d) => str_contains($homeText, $d)) !== [];
        if (($wp['tagline_is_default'] ?? false) || $defaultInPage) {
            $issues['site_tagline_default'] = ['tagline' => $wp['tagline'] ?? null];
        }

        if ($data) {
            $title = trim((string) ($data['title'] ?? ''));
            $brands = array_filter([trim((string) ($wp['blogname'] ?? '')), trim((string) ($wp['site_name'] ?? '')), self::domainBrand($origin)]);
            $hasBrand = array_filter($brands, fn ($b) => mb_strlen($b) >= 2 && mb_stripos($title, $b) !== false) !== [];
            $generic = in_array(mb_strtolower($title), ['خانه', 'صفحه اصلی', 'صفحه‌ی اصلی', 'home', 'homepage', 'index', 'main'], true);

            // عنوانِ نبود/کوتاه/بلند همان title_* است؛ اینجا فقط نبود برند یا عنوان کلی
            if ($title !== '' && ($generic || ! $hasBrand)) {
                $issues['home_title_weak'] = ['value' => $title, 'brand' => array_values($brands)[0] ?? null];
            }

            if (! in_array('WebSite', (array) ($data['schema']['types'] ?? []), true)) {
                $issues['site_name_missing'] = ['site_name' => $wp['site_name'] ?? ($wp['blogname'] ?? null)];
            }

            if (! ($data['icon'] ?? true) && ! ($wp['has_site_icon'] ?? false)) {
                $issues['site_icon_missing'] = [];
            }
        }

        if ($wp !== [] && ($wp['seo_plugin'] ?? null) === null && ! ($wp['essentials_enabled'] ?? false)) {
            $issues['no_seo_plugin'] = [];
        }

        if (($wp['permalink_structure'] ?? null) === '') {
            $issues['plain_permalinks'] = [];
        }

        return $issues + $this->seoPluginConfigIssues((array) ($wp['seo_config'] ?? []));
    }

    /** تنظیمات اشتباه یوآست/رنک مث (افزونه‌ی Sevof ۱.۱۴ به بعد)؛ فقط تشخیص، رفعش دستی است. */
    public function seoPluginConfigIssues(array $config): array
    {
        $issues = [];
        if (count((array) ($config['active_plugins'] ?? [])) > 1) {
            $issues['site_seo_plugins_conflict'] = ['plugins' => array_values($config['active_plugins'])];
        }
        if (($config['noindex'] ?? []) !== []) {
            $issues['site_seo_plugin_noindex'] = ['types' => array_values((array) $config['noindex'])];
        }
        if (($config['sitemap'] ?? true) === false) {
            $issues['site_seo_plugin_sitemap_off'] = [];
        }
        if ($config['org_missing'] ?? false) {
            $issues['site_seo_plugin_org_missing'] = [];
        }
        if (($config['thin_archives'] ?? []) !== []) {
            $issues['site_seo_plugin_thin_archives'] = ['archives' => array_values((array) $config['thin_archives'])];
        }
        if (($config['breadcrumbs'] ?? true) === false) {
            $issues['site_seo_plugin_breadcrumbs_off'] = [];
        }

        return $issues;
    }

    /**
     * لینک خراب فوتر، و (با $theme، یعنی قالب از API عوض نمی‌شود) تصویر بدون alt/ابعاد لوگو و نماد اعتماد، که روی نیمی از
     * صفحه‌ها یا بیشتر هست، و عنوانی که فقط به‌خاطر نام بلند فروشگاه (که پلتفرم به ته همه‌ی عنوان‌ها می‌چسباند) از ۶۰ گذشته،
     * به یک ایراد سطح سایت تبدیل می‌شوند.
     */
    public function collapseTemplateIssues(array $issues, ?SeoAuditPage $home, int $htmlPages, bool $theme = true): array
    {
        $threshold = max(3, (int) ceil($htmlPages / 2));
        $codes = ['broken_external_link' => ['site_template_broken_link', 'links']];
        if ($theme) {
            $codes += ['img_alt_missing' => ['site_template_img_alt', 'images'], 'img_no_dimensions' => ['site_template_img_size', 'images']];
        }
        foreach ($codes as $code => [$siteCode, $key]) {
            $seen = [];
            foreach ($issues as $issue) {
                if ($issue['code'] === $code) {
                    foreach ((array) ($issue['details'][$key] ?? []) as $src) {
                        $seen[$src] = ($seen[$src] ?? 0) + 1;
                    }
                }
            }
            $template = array_keys(array_filter($seen, fn ($n) => $n >= $threshold));
            if ($template === []) {
                continue;
            }
            foreach ($issues as $i => $issue) {
                if ($issue['code'] !== $code) {
                    continue;
                }
                $left = array_values(array_diff((array) $issue['details'][$key], $template));
                if ($left === []) {
                    unset($issues[$i]);
                } else {
                    $issues[$i]['details'][$key] = $left;
                    if (isset($issue['details']['count'])) {
                        $issues[$i]['details']['count'] = max(count($left), (int) $issue['details']['count'] - (count($issue['details'][$key]) - count($left)));
                    }
                }
            }
            $issues[] = ['page' => null, 'code' => $siteCode, 'details' => [$key => array_slice($template, 0, 20), 'count' => count($template)]];
        }

        $shop = $theme ? trim((string) ($home?->data['title'] ?? '')) : '';
        $suffix = ' | '.$shop;
        if ($shop !== '' && mb_strlen($suffix) > PageAnalyzer::TITLE_MAX - SeoAuditFixService::MIN_TITLE) {
            $dropped = 0;
            foreach ($issues as $i => $issue) {
                $value = (string) ($issue['details']['value'] ?? '');
                if ($issue['code'] === 'title_long' && str_ends_with($value, $suffix) && mb_strlen($value) - mb_strlen($suffix) <= PageAnalyzer::TITLE_MAX) {
                    unset($issues[$i]);
                    $dropped++;
                }
            }
            if ($dropped > 0) {
                $issues[] = ['page' => null, 'code' => 'site_name_title_long', 'details' => ['value' => $shop, 'length' => mb_strlen($shop), 'pages' => $dropped]];
            }
        }

        return array_values($issues);
    }

    /** نام برند از دامنه (shop-ali.ir → shop-ali) برای وقتی نام سایت را از وردپرس نداریم. */
    public static function domainBrand(string $origin): string
    {
        $host = preg_replace('/^www\./', '', (string) parse_url($origin, PHP_URL_HOST));

        return (string) strtok((string) $host, '.');
    }

    protected function imageIssues(SeoAuditPage $page, array $results, callable $add): void
    {
        $heavy = [];
        $old = [];
        $oversized = [];
        $broken = [];

        foreach ((array) ($page->data['images'] ?? []) as $image) {
            $result = $results[$image['src']] ?? null;

            if (! $result || $image['tiny']) {
                continue;
            }

            if ($result['status'] >= 400) {
                $broken[$image['src']] = $result['status'];

                continue;
            }

            if ($result['bytes'] !== null && $result['bytes'] > self::HEAVY_IMAGE_BYTES) {
                $heavy[$image['src']] = $result['bytes'];
            }

            // آیکون‌های کوچک به‌خاطر فرمت گزارش نمی‌شوند
            if (preg_match('#image/(jpe?g|png|gif)#', $result['type']) && ($result['bytes'] ?? 0) > 30720) {
                $old[$image['src']] = $result['type'];
            }

            if ($image['width'] && $result['width'] && $result['width'] > 400 && $result['width'] > 2 * $image['width']) {
                $oversized[$image['src']] = $result['width'].'×'.$result['height'].' → shown at '.$image['width'].'px';
            }
        }

        $list = fn (array $map) => array_map(fn ($src, $value) => ['src' => $src, 'value' => $value], array_keys($map), $map);

        if ($broken !== []) {
            $add($page, 'img_broken', ['images' => $list($broken)]);
        }
        if ($heavy !== []) {
            $add($page, 'img_heavy', ['images' => $list($heavy)]);
        }
        if ($old !== []) {
            $add($page, 'img_old_format', ['images' => $list($old)]);
        }
        if ($oversized !== []) {
            $add($page, 'img_oversized', ['images' => $list($oversized)]);
        }
    }

    /**
     * امتیاز سلامت: میانگین امتیاز صفحه‌ها (هر ایراد به اندازه‌ی شدتش کم می‌کند) منهای ایرادهای سطح سایت.
     *
     * @return array{0:int, 1:array}
     */
    public function score(array $issues, int $pageCount): array
    {
        $penalties = [];
        $sitePenalty = 0;
        $categoryPages = [];
        $categorySite = [];
        $severities = ['error' => 0, 'warning' => 0, 'notice' => 0];
        $categories = array_fill_keys(array_keys(IssueCatalog::CATEGORIES), 0);

        foreach ($issues as $issue) {
            $severity = IssueCatalog::severity($issue['code']);
            $severities[$severity]++;
            $categories[IssueCatalog::category($issue['code'])]++;

            $category = IssueCatalog::category($issue['code']);

            if ($issue['page'] === null) {
                $sitePenalty += IssueCatalog::SITE_WEIGHTS[$severity];
                $categorySite[$category] = ($categorySite[$category] ?? 0) + IssueCatalog::SITE_WEIGHTS[$severity];
            } else {
                $id = $issue['page']->id;
                $penalties[$id] = ($penalties[$id] ?? 0) + IssueCatalog::WEIGHTS[$severity];
                $categoryPages[$category][$id] = ($categoryPages[$category][$id] ?? 0) + IssueCatalog::WEIGHTS[$severity];
            }
        }

        $pageCount = max(1, $pageCount);
        $toScore = fn (array $pagePenalties, int $site) => (int) round(max(0, min(100, 100 - array_sum(array_map(fn ($p) => min(100, $p), $pagePenalties)) / $pageCount - $site)));
        $score = $toScore($penalties, $sitePenalty);
        // امتیاز هر دسته به همان روش، فقط با ایرادهای همان دسته
        $categoryScores = [];
        foreach (array_keys(IssueCatalog::CATEGORIES) as $category) {
            $categoryScores[$category] = $toScore($categoryPages[$category] ?? [], $categorySite[$category] ?? 0);
        }

        return [$score, ['severities' => $severities, 'categories' => $categories, 'category_scores' => $categoryScores, 'issues' => count($issues)]];
    }

    // ===============================================================
    //  دریافت صفحه
    // ===============================================================

    /**
     * دریافت آدرس با دنبال کردن دستی ریدایرکت‌ها (تا زنجیره و حلقه دقیق دیده شود).
     *
     * @return array{status:int, headers:array<string,string>, body:string, final_url:string, redirects:list<array{url:string,status:int}>, ms:int, via:string, error?:string}
     */
    public function fetch(string $url, bool $follow = true, ?int $timeout = null): array
    {
        $redirects = [];
        $current = $url;
        $seen = [];
        $challenges = 0;

        for ($hop = 0; $hop <= 10; $hop++) {
            $startedAt = microtime(true);
            // هر قدم (از جمله مقصد ریدایرکت) باید به اینترنت عمومی برود، نه شبکه‌ی داخلی سرور (SSRF)
            $pin = PublicUrl::pin($current);

            if ($pin === null) {
                return self::blocked($current, $redirects);
            }

            try {
                $response = Http::withHeaders($this->headersFor($current))
                    ->withOptions(['verify' => false, 'allow_redirects' => false, 'curl' => $pin])
                    ->connectTimeout((int) config('seobot.audit.connect_timeout', 6))
                    ->timeout($timeout ?? (int) config('seobot.audit.timeout', 12))
                    ->get($current);
            } catch (ConnectionException $e) {
                return ['status' => 0, 'headers' => [], 'body' => '', 'final_url' => $current, 'redirects' => $redirects, 'ms' => (int) ((microtime(true) - $startedAt) * 1000), 'via' => 'direct', 'error' => Str::limit($e->getMessage(), 200)];
            }

            $ms = (int) ((microtime(true) - $startedAt) * 1000);
            $headers = array_change_key_case(array_map(fn ($values) => implode(', ', (array) $values), $response->headers()), CASE_LOWER);
            $status = $response->status();
            $setCookie = $this->rememberCookies($current, $response);

            // دیوار ضدربات (مثل آروان‌کلاد): ریدایرکت به همان آدرس با یک کوکی؛ مرورگر و گوگل با کوکی برمی‌گردند.
            // ریدایرکت یا حلقه‌ی واقعی نیست و ثبت نمی‌شود
            if ($status >= 300 && $status < 400 && $setCookie && $challenges < self::CHALLENGE_RETRIES && ! empty($headers['location'])
                && PageAnalyzer::absolute(explode(', ', $headers['location'])[0], $current) === $current) {
                $challenges++;
                $hop--;

                continue;
            }

            if ($follow && $status >= 300 && $status < 400 && ! empty($headers['location'])) {
                $redirects[] = ['url' => $current, 'status' => $status];
                $seen[$current] = true;
                $current = PageAnalyzer::absolute(explode(', ', $headers['location'])[0], $current);

                if (isset($seen[$current])) {
                    return ['status' => $status, 'headers' => $headers, 'body' => '', 'final_url' => $current, 'redirects' => $redirects, 'ms' => $ms, 'via' => 'direct', 'error' => 'redirect loop'];
                }

                continue;
            }

            return ['status' => $status, 'headers' => $headers, 'body' => $response->body(), 'final_url' => $current, 'redirects' => $redirects, 'ms' => $ms, 'via' => 'direct'];
        }

        return ['status' => 0, 'headers' => [], 'body' => '', 'final_url' => $current, 'redirects' => $redirects, 'ms' => 0, 'via' => 'direct', 'error' => 'too many redirects'];
    }

    public const BLOCKED = 'blocked host';

    protected static function blocked(string $url, array $redirects): array
    {
        return ['status' => 0, 'headers' => [], 'body' => '', 'final_url' => $url, 'redirects' => $redirects, 'ms' => 0, 'via' => 'direct', 'error' => self::BLOCKED];
    }

    protected function origin(string $url): string
    {
        $parts = parse_url($url);

        return strtolower($parts['scheme'] ?? 'https').'://'.strtolower($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    protected static function hash(string $url): string
    {
        return sha1($url);
    }
}
