<?php

namespace App\Services\SeoAudit;

use App\Exceptions\InsufficientCreditException;
use App\Exceptions\SeoFixSkippedException;
use App\Exceptions\SiteUnreachableException;
use App\Jobs\SeoAuditFixJob;
use App\Models\SeoAiAnswer;
use App\Models\SeoAudit;
use App\Models\SeoAuditIssue;
use App\Models\Site;
use App\Models\SiteConnection;
use App\Models\SiteProduct;
use App\Models\WordpressArticle;
use App\Services\AI\ArticleWriterService;
use App\Services\AI\ChatModelResolver;
use App\Services\Shopify\ShopifySeoService;
use App\Services\SubscriptionService;
use App\Services\Wp\PastPostsService;
use App\Services\Wp\SiteSeoService;
use App\Support\ContentLanguage;
use App\Support\PageUrl;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Fixes SEO Doctor issues on the site itself: WordPress through the Sevof Connector plugin, Shopify through the Admin API.
 * رفع کریدیت می‌خواهد (پیدا کردن رایگان است). هر رفع اول «پیشنهاد» می‌شود، کاربر می‌بیند/ویرایش می‌کند
 * و با تأییدش روی سایت می‌رود؛ نسخه‌ی قبلی ذخیره می‌شود و قابل برگرداندن است.
 * - meta_title / meta_description / image_alt: متن با هوش مصنوعی (کریدیت مصرف می‌شود)
 * - h1_demote / arabic_chars / image_dimensions: قطعی و بدون AI
 */
class SeoAuditFixService
{
    public const TITLE_MAX = 60;

    /**
     * کوتاه‌ترین عنوانی که هنوز معنی و کلمه‌ی کلیدی‌اش را نگه می‌دارد؛ اگر نام فروشگاه جای کمتری بگذارد، مشکل نام فروشگاه است
     * (ایراد سطح سایت site_name_title_long) و عنوان صفحه‌ها کوتاه نمی‌شود.
     * turangallery.ir: با ۲۵، « | گالری سنگ و جواهرات توران» فقط ۳۱ کاراکتر جا گذاشت و ۳۳۷ عنوان محصول بریده شد («سنگ راف» حذف شد).
     */
    public const MIN_TITLE = 45;

    public const DESC_MAX = 155;

    /** @var array<int, array{posts: array<string, WordpressArticle>, products: array<string, int>}> */
    protected array $targets = [];

    /** @var array<int, bool> */
    protected array $siteSeoReady = [];

    /** @var array<int, bool> */
    protected array $mediaReady = [];

    /** @var array<int, array> */
    protected array $auditWp = [];

    /** @var array<int, bool> */
    protected array $shopifyReady = [];

    public function __construct(
        protected PastPostsService $posts,
        protected SubscriptionService $subscriptions,
        protected ArticleWriterService $writer,
        protected SiteSeoService $siteSeo,
        protected ShopifySeoService $shopify,
    ) {}

    // ===============================================================
    //  کدام ایراد از اینجا قابل رفع است
    // ===============================================================

    /**
     * از کجا رفع می‌شود:
     *  site        تنظیمات کل سایت از افزونه (دیده شدن در گوگل، نام و شعار، سئوی پایه)
     *  site_meta   عنوان/توضیح هر آدرسی (برگه، محصول، نوشته، صفحه‌ی اصلی) از افزونه‌ی ۱.۱۰ به بعد
     *  wp_post     متن نوشته (alt، H1، حروف عربی، ابعاد تصویر) و عنوان/توضیح با افزونه‌ی قدیمی‌تر
     *  product_seo بخش «سئوی صفحه محصول»
     *  shopify     Shopify store through the Admin API (SEO title/description, image alts and the text of products, collections, pages and articles)
     *
     * @return array{fixable: bool, via: ?string, reason: ?string, ai: bool, plugin_outdated?: bool}
     */
    public function availability(SeoAuditIssue $issue, Site $site): array
    {
        $type = IssueCatalog::fixType($issue->code);
        $result = ['fixable' => false, 'via' => null, 'reason' => null, 'ai' => in_array($type, IssueCatalog::AI_FIXES, true)];

        if ($type === null) {
            return $result;
        }

        if ($this->isShopify($site)) {
            return $this->shopifyAvailability($issue, $type, $result);
        }

        $siteSeo = $this->siteSeoReady[$site->id] ??= (bool) $this->siteSeo->connection($site);

        if (in_array($type, IssueCatalog::SITE_FIXES, true)) {
            // سئوی پایه‌ی Sevof فقط برای سایت بدون افزونه‌ی سئو؛ با Yoast/Rank Math همان‌ها خروجی را می‌سازند
            if ($type === 'seo_essentials' && ($seoPlugin = $this->auditWp($issue)['seo_plugin'] ?? null) !== null) {
                return ['reason' => 'Your SEO plugin ('.$seoPlugin.') outputs this; turn it on in that plugin\'s "Social" and "Advanced" settings.'] + $result;
            }

            return $siteSeo ? ['fixable' => true, 'via' => 'site'] + $result : $this->needsPlugin($site, $result);
        }

        if (! $issue->page) {
            return $result;
        }

        if (in_array($type, ['meta_title', 'meta_description'], true) && PageAnalyzer::isPaginated($issue->page->final_url ?? $issue->page->url)) {
            return ['reason' => 'This is page 2 or later of a listing; its title and description come from the first page of the listing and are not written separately.'] + $result;
        }

        if ($siteSeo && in_array($type, ['meta_title', 'meta_description'], true)) {
            return ['fixable' => true, 'via' => 'site_meta'] + $result;
        }

        $targets = $this->targetsFor($site);
        $hash = PageUrl::hash($issue->page->final_url ?? $issue->page->url);

        // alt تصاویر: داخل متن نوشته از خود متن؛ بقیه (برگه، محصول، قالب) از کتابخانه‌ی رسانه‌ی وردپرس
        if ($type === 'image_alt' && ! ($hash && isset($targets['posts'][$hash]))) {
            if ($this->mediaReady[$site->id] ??= $this->siteSeo->supportsMedia($site)) {
                return ['fixable' => true, 'via' => 'site_media'] + $result;
            }

            if ($hash && isset($targets['products'][$hash]) && $this->posts->connection($site)) {
                return ['fixable' => true, 'via' => 'product_seo'] + $result;
            }

            return $this->needsPlugin($site, $result, SiteSeoService::MEDIA_MIN_VERSION);
        }

        if (! $this->posts->connection($site)) {
            return $this->needsPlugin($site, $result);
        }

        if ($hash && isset($targets['products'][$hash]) && in_array($type, ['meta_title', 'meta_description', 'image_alt'], true)) {
            return ['fixable' => true, 'via' => 'product_seo'] + $result;
        }

        $post = $hash ? ($targets['posts'][$hash] ?? null) : null;

        if (! $post) {
            return ['reason' => 'This page (a page, category or the home page) is not in the site\'s post list and is built by the theme or site settings; fix it manually using the guide. If it is a new post, reload the "Past articles" list from the site.'] + $result;
        }

        if ($post->editable === false && ! in_array($type, ['meta_title', 'meta_description'], true)) {
            return ['reason' => 'This post was built with a page builder and cannot be edited from here.'] + $result;
        }

        return ['fixable' => true, 'via' => 'wp_post'] + $result;
    }

    protected function isShopify(Site $site): bool
    {
        return $this->shopifyReady[$site->id] ??= (bool) $this->shopify->connection($site);
    }

    /** Shopify: every storefront URL backed by an API resource (product, collection, page, article) is changed through the API. */
    protected function shopifyAvailability(SeoAuditIssue $issue, string $type, array $result): array
    {
        if (in_array($type, IssueCatalog::SITE_FIXES, true)) {
            return ['reason' => 'Shopify builds this part itself (store name for Google, sharing tags and canonical URLs), and the API cannot change it. Complete the store name and description in Shopify admin > Online Store > Preferences.'] + $result;
        }

        if (! $issue->page) {
            return $result;
        }

        $url = $issue->page->final_url ?? $issue->page->url;
        $target = ShopifySeoService::target($url);

        if ($target === null) {
            return ['reason' => in_array(trim((string) parse_url($url, PHP_URL_PATH), '/'), [''], true)
                ? 'The home page title and description come from Shopify admin > Online Store > Preferences; change them there as the guide explains.'
                : 'This page (search, tag, blog listing or another page the theme builds) cannot be edited through the Shopify API; fix it in the theme editor as the guide explains.'] + $result;
        }

        if (in_array($type, ['meta_title', 'meta_description'], true) && PageAnalyzer::isPaginated($url)) {
            return ['reason' => 'This is page 2 or later of a listing; its title and description come from the first page of the listing and are not written separately.'] + $result;
        }

        if (in_array($type, ['h1_demote', 'arabic_chars', 'image_dimensions'], true) && ShopifySeoService::contentField($target['kind']) === null) {
            return ['reason' => 'This page has no text to edit in Shopify; the issue comes from the store theme.'] + $result;
        }

        return ['fixable' => true, 'via' => 'shopify'] + $result;
    }

    protected function needsPlugin(Site $site, array $result, string $minVersion = SiteSeoService::MIN_PLUGIN_VERSION): array
    {
        if ($this->siteSeo->outdated($site, $minVersion)) {
            return ['reason' => 'To fix this automatically, update the Sevof Connector plugin to version '.$minVersion.' or later.', 'plugin_outdated' => true] + $result;
        }

        return ['reason' => $site->shopifyConnection?->isConnected()
            ? 'This item can only be fixed automatically on WordPress sites for now; see the AI guide.'
            : 'To fix this automatically, connect your WordPress site with the Sevof Connector plugin.'] + $result;
    }

    /**
     * اگر سایت با آخرین افزونه‌ی Sevof وصل باشد، Sevof این ایراد را خودش رفع می‌کند؟
     * برای اینکه حتی پیش از اتصال، کاربر ببیند Sevof چه چیزهایی را برایش درست می‌کند.
     */
    public function couldFix(SeoAuditIssue $issue, Site $site): bool
    {
        $type = IssueCatalog::fixType($issue->code);

        if ($type === null || $type === 'product_seo') {
            return false;
        }

        if ($this->isShopify($site)) {
            return $this->availability($issue, $site)['fixable'];
        }

        if (in_array($type, IssueCatalog::SITE_FIXES, true)) {
            return $type !== 'seo_essentials' || ($this->auditWp($issue)['seo_plugin'] ?? null) === null;
        }

        if (! $issue->page) {
            return false;
        }

        if (in_array($type, ['meta_title', 'meta_description'], true)) {
            return ! PageAnalyzer::isPaginated($issue->page->final_url ?? $issue->page->url);
        }

        // alt از کتابخانه‌ی رسانه برای هر صفحه؛ بقیه‌ی تغییرهای متن فقط برای نوشته‌های شناخته‌شده
        return $type === 'image_alt' || $this->post($issue, $site) !== null;
    }

    /** وضعیت وردپرس همان اسکن (افزونه‌ی سئو و...)، یک بار برای هر اسکن. */
    protected function auditWp(SeoAuditIssue $issue): array
    {
        return $this->auditWp[$issue->seo_audit_id] ??= (array) (SeoAudit::find($issue->seo_audit_id)?->site_checks['wp'] ?? []);
    }

    /** کلید یک تغییر: چند ایراد که یک چیز را عوض می‌کنند (مثلاً عنوان کوتاه + عنوان بدون برند) یک بار رفع می‌شوند. */
    /**
     * تغییرهایی که Sevof در اسکن‌های قبلی همین سایت انجام داده (یا انجامش اثری نداشت)؛
     * اگر ایراد باز هم دیده شود (کش سایت، قالب ثابت) دوباره ساخته و کریدیتش کم نمی‌شود.
     *
     * @return array<string, true> کلید repeatKey
     */
    public function doneBefore(SeoAudit $audit): array
    {
        $keys = [];
        $rows = SeoAuditIssue::query()
            ->whereIn('seo_audit_id', SeoAudit::where('site_id', $audit->site_id)->where('id', '<', $audit->id)->select('id'))
            ->whereIn('fix_status', [SeoAuditIssue::FIX_APPLIED, SeoAuditIssue::FIX_FAILED])
            ->with('page:id,url')
            ->get(['id', 'code', 'seo_audit_page_id', 'fix_status', 'fix']);

        $shopify = $audit->site && $this->isShopify($audit->site);
        // آنچه همین اسکن روی سایت دید، برای سنجیدن اینکه عنوان/توضیح نوشته‌شده واقعاً روی صفحه هست
        // فقط همین دو کلید خوانده می‌شود؛ گرفتن کل ستون data برای یک اسکن ۲۰۰۰ صفحه‌ای
        // بیش از ۱۰۰ مگابایت حافظه می‌گرفت و صفحه‌ی دکتر سئو با خطا بالا نمی‌آمد.
        // MySQL needs json_unquote; SQLite's json_extract already returns plain text
        $json = fn (string $key) => $audit->getConnection()->getDriverName() === 'sqlite'
            ? "json_extract(data, '$.{$key}')"
            : "nullif(json_unquote(json_extract(data, '$.{$key}')), 'null')";
        $live = $audit->pages()
            ->selectRaw('url, final_url, '.$json('title').' as page_title, '.$json('meta_description').' as page_meta_description')
            ->get()
            ->mapWithKeys(fn ($p) => [PageAnalyzer::comparable($p->final_url ?? $p->url) => [
                'title' => $p->page_title,
                'meta_description' => $p->page_meta_description,
            ]]);
        // صفحه‌هایی که این اسکن هنوز عنوان/توضیحشان را تکراری می‌بیند؛ حتی اگر قبلاً خودمان نوشته باشیم، کار تمام نیست
        $duplicates = $audit->issues()->whereIn('code', ['title_duplicate', 'meta_desc_duplicate'])->with('page:id,url')->get()
            ->mapWithKeys(fn ($i) => [PageAnalyzer::comparable((string) $i->page?->url).'|'.IssueCatalog::fixType($i->code) => true]);

        foreach ($rows as $row) {
            // titles written without room for the store-name suffix are redone with the right cap
            if ($shopify && IssueCatalog::fixType($row->code) === 'meta_title' && empty($row->fix['proposal']['max_length']) && empty($row->fix['max_length'])) {
                continue;
            }

            // «اعمال شد» ولی این اسکن متن نوشته‌شده را روی صفحه نمی‌بیند (کش، قالب، Yoast بایگانی‌ها): دوباره فرستاده می‌شود؛
            // جواب از حافظه می‌آید، پس کریدیتی کم نمی‌شود
            $type = IssueCatalog::fixType($row->code);
            $written = trim((string) ($row->fix['proposal']['value'] ?? ''));
            if ($row->page && isset($duplicates[PageAnalyzer::comparable($row->page->url).'|'.$type])) {
                continue;
            }
            if ($row->fix_status === SeoAuditIssue::FIX_APPLIED && in_array($type, ['meta_title', 'meta_description'], true) && $written !== '' && $row->page) {
                $data = $live[PageAnalyzer::comparable($row->page->url)] ?? null;
                if ($data !== null && ! str_contains((string) ($data[$type === 'meta_title' ? 'title' : 'meta_description'] ?? ''), $written)) {
                    continue;
                }
            }

            // true: روی سایت اعمال شده؛ 'no_effect': از اینجا رفع‌شدنی نیست (هیچ‌کدام دوباره پیشنهاد نمی‌شوند)
            if ($row->fix_status === SeoAuditIssue::FIX_APPLIED || ! empty($row->fix['no_effect'])) {
                $key = self::repeatKey($row);
                $keys[$key] = ($keys[$key] ?? null) === true || $row->fix_status === SeoAuditIssue::FIX_APPLIED ? true : 'no_effect';
            }
        }

        return $keys;
    }

    /** همان changeKey ولی با آدرس صفحه، تا بین اسکن‌های مختلف یکی باشد. */
    public static function repeatKey(SeoAuditIssue $issue): string
    {
        $type = (string) IssueCatalog::fixType($issue->code);

        return in_array($type, IssueCatalog::SITE_FIXES, true) ? 'site|'.$type : rtrim((string) $issue->page?->url, '/').'|'.$type;
    }

    public static function changeKey(SeoAuditIssue $issue): string
    {
        $type = (string) IssueCatalog::fixType($issue->code);

        return in_array($type, IssueCatalog::SITE_FIXES, true) ? 'site|'.$type : 'page-'.$issue->seo_audit_page_id.'|'.$type;
    }

    /** مشخصات رفع یک ایراد (مسیر، هدف و قفل)، یا null اگر از اینجا قابل رفع نیست. */
    public function prepare(SeoAuditIssue $issue, Site $site): ?array
    {
        $availability = $this->availability($issue, $site);
        $base = ['type' => IssueCatalog::fixType($issue->code), 'via' => $availability['via']];

        if ($availability['via'] === 'wp_post') {
            $post = $this->post($issue, $site);

            return $post ? $base + ['post_id' => $post->id, 'lock' => 'post-'.$post->id] : null;
        }

        if ($availability['via'] === 'shopify') {
            $url = $issue->page->final_url ?? $issue->page->url;
            $target = ShopifySeoService::target($url);

            return $base + ['target' => $target, 'url' => $url, 'lock' => 'shopify-'.$target['kind'].'-'.$target['id']];
        }

        return match ($availability['via']) {
            'site' => $base + ['lock' => 'site-'.$site->id],
            'site_meta', 'site_media' => $base + ['url' => $issue->page->final_url ?? $issue->page->url, 'lock' => 'page-'.$issue->seo_audit_page_id],
            default => null,
        };
    }

    public function post(SeoAuditIssue $issue, Site $site): ?WordpressArticle
    {
        $hash = PageUrl::hash($issue->page?->final_url ?? $issue->page?->url);

        return $hash ? ($this->targetsFor($site)['posts'][$hash] ?? null) : null;
    }

    /** @return array{posts: array<string, WordpressArticle>, products: array<string, int>} */
    protected function targetsFor(Site $site): array
    {
        if (isset($this->targets[$site->id])) {
            return $this->targets[$site->id];
        }

        $posts = [];
        // مقاله‌ی خود Sevof (managed = true) از اینجا رفع نمی‌شود؛ نسخه‌ی Sevof مرجع است و
        // ویرایش مستقیم پست، در «به‌روزرسانی مقاله» بعدی بازنویسی می‌شد.
        WordpressArticle::where('site_id', $site->id)->whereNotNull('wp_post_id')->whereNotNull('url')
            ->where(fn ($q) => $q->whereNull('managed')->orWhere('managed', false))
            ->get(['id', 'site_id', 'wp_post_id', 'url', 'title', 'editable', 'not_editable_reason'])
            ->each(function (WordpressArticle $post) use (&$posts) {
                if ($hash = PageUrl::hash($post->url)) {
                    $posts[$hash] = $post;
                }
            });

        $products = [];
        SiteProduct::where('site_id', $site->id)->whereNotNull('url')->get(['id', 'url'])->each(function (SiteProduct $product) use (&$products) {
            if ($hash = PageUrl::hash($product->url)) {
                $products[$hash] = $product->id;
            }
        });

        return $this->targets[$site->id] = ['posts' => $posts, 'products' => $products];
    }

    // ===============================================================
    //  شروع رفع (تکی یا گروهی)
    // ===============================================================

    /**
     * @param  iterable<SeoAuditIssue>  $issues
     * @return array{queued: int, skipped: int}
     */
    public function queue(Site $site, iterable $issues, bool $fresh = false): array
    {
        $user = $site->user ?? throw new RuntimeException('Site owner not found.');

        if (! $this->subscriptions->hasAvailableCredit($user)) {
            throw new InsufficientCreditException('Fixing issues needs an active plan with credits. Finding issues is always free.');
        }

        $queued = 0;
        $skipped = 0;
        // روی یک نوشته در هر لحظه فقط یک تغییر؛ بقیه بعد از تمام شدن قبلی
        $postsInBatch = [];

        $changes = [];

        foreach ($issues as $issue) {
            $fix = $this->prepare($issue, $site);

            // «متن تازه»: پیشنهاد آماده هم دوباره نوشته می‌شود؛ بدون آن، پیشنهاد آماده همان است که هست
            if (! $fix || isset($changes[self::changeKey($issue)]) || in_array($issue->fix_status, [...SeoAuditIssue::FIX_BUSY, ...($fresh ? [] : [SeoAuditIssue::FIX_READY]), SeoAuditIssue::FIX_APPLIED], true)) {
                $skipped++;

                continue;
            }

            $changes[self::changeKey($issue)] = true;
            $issue->update(['fix_status' => SeoAuditIssue::FIX_GENERATING, 'fix_error' => null, 'fix' => $fix + ($fresh ? ['fresh' => true] : [])]);
            $delay = ($postsInBatch[$fix['lock']] ?? 0) * 20;
            $postsInBatch[$fix['lock']] = ($postsInBatch[$fix['lock']] ?? 0) + 1;
            SeoAuditFixJob::dispatch($issue->id, 'generate')->delay(now()->addSeconds($delay + intdiv($queued, 5)));
            $queued++;
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    // ===============================================================
    //  ساخت پیشنهاد (داخل Job)
    // ===============================================================

    public function generate(SeoAuditIssue $issue): void
    {
        try {
            $this->generateProposal($issue);
        } catch (SeoFixSkippedException $e) {
            // از اینجا رفع‌شدنی نیست (از قالب می‌آید، آدرس نوشته نیست…): یک بار ثبت می‌شود و در اسکن‌های بعد دوباره پیشنهاد نمی‌شود
            $issue->update(['fix' => (array) $issue->fix + ['no_effect' => true]]);

            throw $e;
        }
    }

    protected function generateProposal(SeoAuditIssue $issue): void
    {
        $issue->loadMissing('page', 'audit.site.user');
        $site = $issue->audit->site;
        $user = $site->user;
        $via = $issue->fix['via'] ?? 'wp_post';

        if ($via === 'shopify') {
            if (! $this->subscriptions->hasAvailableCredit($user)) {
                throw new InsufficientCreditException('You do not have enough credits to fix this issue.');
            }

            app()->bind('current_ai_user', fn () => $user);
            $issue->update(['fix_status' => SeoAuditIssue::FIX_READY, 'fix_error' => null, 'fix' => array_merge((array) $issue->fix, ['proposal' => $this->proposeShopify($issue, $site)])]);

            return;
        }

        if ($via !== 'wp_post') {
            if (! $this->subscriptions->hasAvailableCredit($user)) {
                throw new InsufficientCreditException('You do not have enough credits to fix this issue.');
            }

            app()->bind('current_ai_user', fn () => $user);
            $connection = $this->siteSeo->connection($site) ?? throw new RuntimeException('The Sevof Connector plugin (version '.SiteSeoService::MIN_PLUGIN_VERSION.' or later) is not connected.');
            $proposal = match ($via) {
                'site' => $this->proposeSite($issue, $site, $connection),
                'site_media' => $this->proposeMediaAlts($issue, $site, $this->mediaAltTargets($issue, $connection)),
                default => $this->proposeSiteMeta($issue, $site, $connection),
            };
            $issue->update(['fix_status' => SeoAuditIssue::FIX_READY, 'fix_error' => null, 'fix' => array_merge((array) $issue->fix, ['proposal' => $proposal])]);

            return;
        }

        $post = WordpressArticle::find($issue->fix['post_id'] ?? 0) ?? throw new RuntimeException('This page\'s post is no longer in the list.');
        $connection = $this->posts->connection($site) ?? throw new RuntimeException('WordPress is not connected.');

        if (! $this->subscriptions->hasAvailableCredit($user)) {
            throw new InsufficientCreditException('You do not have enough credits to fix this issue.');
        }

        $remote = $this->posts->fetch($connection, (int) $post->wp_post_id);
        $type = IssueCatalog::fixType($issue->code);
        $content = (string) ($remote['content'] ?? '');
        $seoPlugin = $remote['seo']['plugin'] ?? null;
        $current = ['meta_title' => (string) ($remote['seo']['meta_title'] ?? ''), 'meta_description' => (string) ($remote['seo']['meta_description'] ?? '')];

        if (in_array($type, ['meta_title', 'meta_description'], true) && ! $seoPlugin) {
            throw new RuntimeException('No SEO plugin (Yoast or Rank Math) is active on the site, so the Google title and description cannot be set. Install one of them.');
        }

        if (! in_array($type, ['meta_title', 'meta_description'], true) && empty($remote['editable'])) {
            throw new RuntimeException('This post was built with a page builder and cannot be edited from here.');
        }

        app()->bind('current_ai_user', fn () => $user);

        $proposal = match ($type) {
            'meta_title', 'meta_description' => $this->proposeMeta($issue, $site, $type, $current, $content, (string) $post->title),
            'image_alt' => $this->proposeAlts($issue, $site, $content, $post),
            'h1_demote' => $this->proposeH1($content),
            'arabic_chars' => $this->proposeArabic($content, $seoPlugin ? $current : []),
            'image_dimensions' => $this->proposeDimensions($content, $issue->page->final_url ?? $issue->page->url),
            default => throw new RuntimeException('This issue has no automatic fix.'),
        };

        $issue->update([
            'fix_status' => SeoAuditIssue::FIX_READY,
            'fix_error' => null,
            'fix' => array_merge((array) $issue->fix, ['type' => $type, 'via' => 'wp_post', 'post_id' => $post->id, 'lock' => 'post-'.$post->id, 'proposal' => $proposal]),
        ]);
    }

    /** A proposal for a Shopify storefront page, from the current state of its API resource. */
    protected function proposeShopify(SeoAuditIssue $issue, Site $site): array
    {
        $connection = $this->shopify->connection($site) ?? throw new RuntimeException('The Shopify store is not connected; reconnect it in the site settings.');
        $type = (string) $issue->fix['type'];
        $entity = $this->shopify->read($connection, (array) $issue->fix['target']);
        $content = (string) ($entity['content'] ?? '');
        $meta = ['meta_title' => $entity['seo_title'], 'meta_description' => $entity['seo_description']];
        $data = (array) $issue->page->data;

        return match ($type) {
            'meta_title', 'meta_description' => $this->proposeMeta($issue, $site, $type, $meta,
                trim(strip_tags($content)) !== '' ? $content : (string) ($data['excerpt'] ?? ''),
                $entity['name'] ?: (string) ($data['h1'][0] ?? $data['title'] ?? ''), titleMax: self::storeTitleMax($issue)),
            'image_alt' => $this->proposeMediaAlts($issue, $site, $this->shopifyAltTargets($issue, $entity)),
            'h1_demote' => $this->proposeH1($content),
            'arabic_chars' => $this->proposeArabic($content, $meta),
            'image_dimensions' => $this->proposeDimensions($content, (string) $issue->fix['url']),
            default => throw new RuntimeException('This issue has no automatic fix.'),
        };
    }

    /**
     * Only images whose alt the Shopify API really writes (product media, the collection/article image, or images
     * in the body text, without alt); the rest (banner, logo, other product cards) are dropped before the AI runs.
     *
     * @return list<string>
     */
    protected function shopifyAltTargets(SeoAuditIssue $issue, array $entity): array
    {
        $editable = [];
        foreach ((array) ($entity['images'] ?? []) as $image) {
            if (trim((string) $image['alt']) === '') {
                $editable[self::fileName((string) $image['url'])] = true;
            }
        }
        preg_match_all('/<img\b[^>]*>/i', (string) ($entity['content'] ?? ''), $tags);
        foreach ($tags[0] as $tag) {
            if (preg_match('/\bsrc\s*=\s*["\']([^"\']+)/i', $tag, $src) && ! preg_match('/\balt\s*=\s*["\']\s*[^"\'\s]/i', $tag)) {
                $editable[self::fileName(html_entity_decode($src[1]))] = true;
            }
        }

        $targets = array_values(array_filter((array) ($issue->details['images'] ?? []), fn ($src) => is_string($src) && isset($editable[self::fileName($src)])));
        if ($targets === []) {
            $issue->update(['fix' => (array) $issue->fix + ['no_effect' => true]]);

            throw new SeoFixSkippedException('These images already have alt text in Shopify or are not part of this product or page text (banner, logo or other product cards); set their alt text in the Shopify theme editor. No credit was used.');
        }

        return $targets;
    }

    /** عنوان/توضیح هر آدرس سایت از طریق افزونه؛ متن صفحه از خود اسکن می‌آید. */
    protected function proposeSiteMeta(SeoAuditIssue $issue, Site $site, SiteConnection $connection): array
    {
        $field = (string) $issue->fix['type'];
        $remote = $this->siteSeo->meta($connection, (string) $issue->fix['url']);
        $current = ['meta_title' => (string) ($remote['meta_title'] ?? ''), 'meta_description' => (string) ($remote['meta_description'] ?? '')];
        $data = (array) $issue->page->data;

        return $this->proposeMeta($issue, $site, $field, $current, (string) ($data['excerpt'] ?? ''), (string) ($remote['title'] ?? ($data['h1'][0] ?? $data['title'] ?? '')), ($remote['type'] ?? '') === 'home');
    }

    /** تنظیمات کل سایت: دیده شدن در گوگل، سئوی پایه‌ی Sevof، نام و شعار سایت. */
    protected function proposeSite(SeoAuditIssue $issue, Site $site, SiteConnection $connection): array
    {
        $status = $this->siteSeo->status($connection);

        switch ($issue->fix['type']) {
            case 'site_visibility':
                if (($status['search_visible'] ?? true) !== false) {
                    throw new RuntimeException('Search engine visibility is already on in WordPress; the home page noindex comes from the SEO plugin or the theme. Set the home page to "index" in your SEO plugin.');
                }

                return ['values' => ['search_visible' => true], 'summary' => 'WordPress\'s "Discourage search engines" option will be turned off so Google can see every page, including the home page.'];

            case 'seo_essentials':
                if (($status['seo_plugin'] ?? null) !== null) {
                    throw new RuntimeException('An SEO plugin is active on the site; Sevof uses it.');
                }

                return ['values' => ['essentials' => true], 'summary' => 'Sevof\'s SEO essentials will be turned on: meta descriptions, social sharing tags, the site name for Google and a sitemap, with no other plugin needed.'];

            case 'site_identity':
                return $this->proposeIdentity($issue, $site, $status);
        }

        throw new RuntimeException('This issue has no automatic fix.');
    }

    /** نام برند (همان چیزی که مردم جستجو می‌کنند)، نام جایگزین و شعار؛ با هوش مصنوعی و از روی خود سایت. */
    protected function proposeIdentity(SeoAuditIssue $issue, Site $site, array $status): array
    {
        $home = $issue->audit->pages()->where('depth', 0)->first();
        $data = (array) ($home?->data ?? []);
        $blogname = trim((string) ($status['blogname'] ?? ''));
        $genericName = $blogname === '' || preg_match('/^(my )?wordpress|^وردپرس$|^سایت من$/iu', $blogname) === 1;
        $tagline = (string) ($status['tagline'] ?? '');
        $needsTagline = ($status['tagline_is_default'] ?? false) || trim($tagline) === '';
        $language = ContentLanguage::forSite($site);

        $result = $this->remembered($issue, 'site|identity', fn () => $this->writer->chat(
            model: $this->modelFor($site),
            system: 'تو متخصص برند و سئوی فارسی هستی. از روی اطلاعات سایت سه چیز بساز: '
                .'site_name: نام برند سایت دقیقاً همان‌طور که مردم در گوگل جستجو می‌کنند (کوتاه؛ «فروشگاه اینترنتی» و مانند آن را اضافه نکن مگر جزء نام باشد). اگر نام فعلی وردپرس درست است همان را برگردان. '
                .'alternate_name: شکل دیگر همان نام که کاربر ممکن است جستجو کند (مثلاً انگلیسی یا نام دامنه)، یا رشته‌ی خالی. '
                .'tagline: شعار کوتاه (۲۵ تا ۶۰ کاراکتر) که دقیقاً بگوید سایت چه کاری می‌کند، طبیعی و بدون اغراق. فقط از حروف فارسی «ی» و «ک» استفاده کن.',
            user: "دامنه: {$site->domain}\nنام فعلی سایت در وردپرس: ".($blogname ?: '—')."\nشعار فعلی: ".($tagline ?: '—')
                ."\nحوزه‌ی کاری: ".($site->niche ?: '—')."\nخلاصه‌ی سایت: ".Str::limit((string) $site->summary, 800)
                ."\nعنوان صفحه‌ی اصلی: ".($data['title'] ?? '—')."\nH1 صفحه‌ی اصلی: ".implode(' | ', (array) ($data['h1'] ?? []))
                ."\nمتن صفحه‌ی اصلی: ".Str::limit((string) ($data['excerpt'] ?? ''), 900),
            schemaName: 'seo_audit_site_identity',
            schema: ['type' => 'object', 'additionalProperties' => false, 'required' => ['site_name', 'alternate_name', 'tagline'], 'properties' => [
                'site_name' => ['type' => 'string'], 'alternate_name' => ['type' => 'string'], 'tagline' => ['type' => 'string'],
            ]],
            temperature: 0.3,
            timeout: 90,
            maxTokens: 500,
            language: $language,
            usageMetadata: ['seo_audit_issue_id' => $issue->id],
        ), fn (array $r) => trim((string) ($r['site_name'] ?? '')) !== '');

        $clean = fn ($v, $max) => Str::limit(self::persianLetters(trim(strip_tags((string) $v)), $language), $max, '');
        $name = $clean($result['site_name'] ?? '', 60) ?: $blogname;

        if ($name === '') {
            throw new RuntimeException('The AI did not produce a usable name; please try again.');
        }

        $values = ['site_name' => $name, 'alternate_name' => $clean($result['alternate_name'] ?? '', 60)];
        $newTagline = $needsTagline ? $clean($result['tagline'] ?? '', 80) : '';
        if ($newTagline !== '') {
            $values['tagline'] = $newTagline;
        }
        if ($genericName) {
            $values['blogname'] = $name;
        }
        // بدون افزونه‌ی سئو، نام سایت فقط با سئوی پایه‌ی Sevof به Schema می‌رسد
        if (($status['seo_plugin'] ?? null) === null) {
            $values['essentials'] = true;
        }

        return [
            'values' => $values,
            'summary' => 'The site name for Google will be set to "'.$name.'"'.($values['alternate_name'] !== '' ? ' (or "'.$values['alternate_name'].'")' : '').($newTagline !== '' ? ' and the tagline to "'.$newTagline.'"' : '').'.',
        ];
    }

    /**
     * Shopify themes append the store name to the SEO title ("Title – Store", some themes "Title | Store");
     * the title must be short enough to stay within 60 characters with it.
     * Store name = the home page title, else the last " – …" / " | …" part of this page's title.
     */
    public static function storeTitleMax(SeoAuditIssue $issue): int
    {
        $rendered = trim((string) ($issue->page->title ?? ($issue->page->data['title'] ?? '')));
        $shop = trim((string) $issue->audit->pages()->where('depth', 0)->value('title'));
        $suffix = 0;

        foreach ([' – ', ' — ', ' | ', ' - '] as $separator) {
            if ($shop !== '' && $rendered !== $shop && str_ends_with($rendered, $separator.$shop)) {
                $suffix = mb_strlen($separator.$shop);

                break;
            }
        }

        if ($suffix === 0) {
            foreach ([' – ', ' — ', ' | '] as $separator) {
                if (($at = mb_strrpos($rendered, $separator)) !== false) {
                    $suffix = max($suffix, mb_strlen($rendered) - $at);
                }
            }
        }

        $max = PageAnalyzer::TITLE_MAX - $suffix;

        // نام فروشگاه آن‌قدر بلند است که هیچ عنوانی با آن زیر ۶۰ نمی‌ماند (ایراد سطح سایت site_name_title_long)؛ فقط خود عنوان زیر ۶۰
        return $max < self::MIN_TITLE ? PageAnalyzer::TITLE_MAX : $max;
    }

    /**
     * نام برندی که در عنوان‌های جدید می‌آید: همانی که عنوان‌های فعلی سایت با آن تمام می‌شوند.
     * crystaldatiss.com: همه‌ی عنوان‌ها « | کریستال داتیس» بودند ولی نام سایت در Rank Math «فروشگاه مبلمان» بود
     * و ۷۷ عنوان با آن بازنویسی شد. ترتیب: نام وردپرس اگر انتهای عنوان‌ها هست، بعد رایج‌ترین انتهای عنوان‌ها (دست‌کم ۳ صفحه)،
     * بعد نام وردپرس (اگر پیش‌فرض نیست)، بعد نام سایت افزونه‌ی سئو.
     */
    public static function brandFromTitles(array $titles, string $blogname, string $seoSiteName): string
    {
        $blogname = trim($blogname);
        $generic = $blogname === '' || preg_match('/^(my )?wordpress|^وردپرس$|^سایت من$/iu', $blogname) === 1;
        $suffixes = [];

        foreach ($titles as $title) {
            if (preg_match('/\s[|\-–—]\s([^|\-–—]{2,40})$/u', trim((string) $title), $m)) {
                $suffix = trim($m[1]);
                $suffixes[$suffix] = ($suffixes[$suffix] ?? 0) + 1;
            }
        }

        if (! $generic && isset($suffixes[$blogname])) {
            return $blogname;
        }

        arsort($suffixes);
        $top = array_key_first($suffixes);

        if ($top !== null && $suffixes[$top] >= 3) {
            return $top;
        }

        return $generic ? trim($seoSiteName) : $blogname;
    }

    /** @param  ?int  $titleMax  title cap when the store (Shopify theme) appends " – Store name" itself */
    protected function proposeMeta(SeoAuditIssue $issue, Site $site, string $field, array $current, string $content, string $pageTitle, bool $isHome = false, ?int $titleMax = null): array
    {
        $brandAppended = $titleMax !== null;
        $page = $issue->page;
        $data = (array) $page->data;
        $isTitle = $field === 'meta_title';
        $language = ContentLanguage::forSite($site);
        $others = $issue->audit->pages()->where('id', '!=', $page->id)->whereNotNull('title')->limit(40)->pluck('title')->all();
        $headings = implode("\n", array_map(fn ($h) => str_repeat('#', $h['level']).' '.$h['text'], array_slice((array) ($data['headings'] ?? []), 0, 25)));
        $text = Str::limit(trim((string) preg_replace('/\s+/u', ' ', strip_tags($content))), 2500);
        $limit = $isTitle ? ($brandAppended ? 'حداکثر '.$titleMax.' کاراکتر (بهتر '.max(20, $titleMax - 10).' تا '.$titleMax.')' : '۴۵ تا ۶۰ کاراکتر') : '۱۲۰ تا ۱۵۵ کاراکتر';
        $brandRule = $brandAppended
            ? 'نام برند یا فروشگاه را در عنوان ننویس؛ فروشگاه خودش « | نام فروشگاه» را به انتهای عنوان اضافه می‌کند.'
            : 'اگر جا هست نام برند سایت را با « | » در انتها بیاور.';

        // ایراد «تکراری»: متن فعلی که با صفحه‌های دیگر یکی است؛ جواب ذخیره‌شده‌ای که خودش همین است به کار نمی‌آید
        $duplicate = in_array($issue->code, ['title_duplicate', 'meta_desc_duplicate'], true) ? trim((string) ($issue->details['value'] ?? '')) : '';

        $system = $isTitle
            ? "تو متخصص سئوی فارسی هستی. برای این صفحه یک «عنوان سئو» (title tag) بنویس: {$limit}، کلمه‌ی کلیدی اصلی صفحه نزدیک ابتدای عنوان، طبیعی و کلیک‌خور، بدون کلمات اغراق‌آمیز و بدون تکرار کلمه. {$brandRule} مدل، سایز، ظرفیت یا کدی که در نام صفحه هست (کد مدل، وزن یا ابعادی که عیناً در نام صفحه آمده) را حتماً نگه دار؛ همین است که این صفحه را از محصول‌های مشابه جدا می‌کند. نباید با عنوان صفحه‌های دیگر سایت یکی باشد. فقط از حروف فارسی «ی» و «ک» استفاده کن."
            : "تو متخصص سئوی فارسی هستی. برای این صفحه «توضیحات متا» بنویس: {$limit}، یک یا دو جمله‌ی کامل که دقیقاً بگوید کاربر در این صفحه چه پیدا می‌کند، کلمه‌ی کلیدی اصلی به‌طور طبیعی در آن باشد و با یک دعوت ملایم به خواندن/خرید تمام شود. ادعای نادرست، قیمت یا عددی که در متن نیست ننویس. مدل، سایز، ظرفیت یا کدی که در نام صفحه هست (کد مدل، وزن یا ابعادی که عیناً در نام صفحه آمده) را حتماً نگه دار؛ همین است که این صفحه را از محصول‌های مشابه جدا می‌کند. نباید با توضیح صفحه‌های دیگر یکی باشد. فقط از حروف فارسی «ی» و «ک» استفاده کن.";

        $wp = (array) ($issue->audit->site_checks['wp'] ?? []);
        $brand = self::brandFromTitles(
            $issue->audit->pages()->whereNotNull('title')->limit(300)->pluck('title')->all(),
            (string) ($wp['blogname'] ?? ''),
            (string) ($wp['site_name'] ?? ''),
        ) ?: SeoAuditService::domainBrand('https://'.$site->domain);
        if ($isHome) {
            // صفحه‌ی اصلی: مهم‌ترین عنوان سایت برای جستجوی اسم برند
            $system .= $isTitle
                ? " این صفحه‌ی اصلی سایت است: عنوان باید با نام برند «{$brand}» شروع شود و بعد از « | » در چند کلمه بگوید سایت چه کاری می‌کند (مثلاً «{$brand} | فروش آنلاین لوازم خانگی با ارسال سریع»)."
                : " این صفحه‌ی اصلی سایت است: نام برند «{$brand}» را بیاور و بگو سایت چه چیزی ارائه می‌کند و چرا باید آن را انتخاب کرد.";
        }

        $user = "سایت: {$site->domain} (نام برند: {$brand})\nآدرس صفحه: {$page->url}\nعنوان صفحه: {$pageTitle}\n"
            .'عنوان سئوی فعلی: '.($current['meta_title'] ?: ($data['title'] ?? '—'))."\n"
            .'توضیحات متای فعلی: '.($current['meta_description'] ?: ($data['meta_description'] ?? '—'))."\n\n"
            ."هدینگ‌های صفحه:\n{$headings}\n\nمتن صفحه (خلاصه):\n{$text}\n\n"
            .($others !== [] ? "عنوان صفحه‌های دیگر سایت (تکراری ننویس):\n- ".implode("\n- ", array_slice($others, 0, 40)) : '')
            .($duplicate !== '' ? "\n\nمتن فعلی این صفحه («{$duplicate}») با این صفحه‌ها یکی است؛ متنی بنویس که این صفحه را از آن‌ها جدا کند:\n- ".implode("\n- ", array_map('rawurldecode', array_slice((array) ($issue->details['same_as'] ?? []), 0, 10))) : '');

        $result = $this->remembered($issue, self::metaKey($issue, $field), fn () => $this->writer->chat(
            model: $this->modelFor($site),
            system: $system,
            user: $user,
            schemaName: 'seo_audit_'.$field,
            schema: ['type' => 'object', 'additionalProperties' => false, 'required' => ['value'], 'properties' => ['value' => ['type' => 'string']]],
            temperature: 0.4,
            timeout: 90,
            maxTokens: 400,
            language: $language,
            usageMetadata: ['seo_audit_issue_id' => $issue->id],
        // Shopify: an old answer that does not fit the current cap (store name suffix) is written again
        // عنوان ذخیره‌شده با برند اشتباه (مثلاً « | فروشگاه مبلمان») دوباره نوشته می‌شود
        ), fn (array $r) => trim((string) ($r['value'] ?? '')) !== '' && ! ($isTitle && $brandAppended && mb_strlen((string) $r['value']) > $titleMax)
            && $this->proposalProblem((string) $r['value'], $issue, $isTitle, $current, $pageTitle, $headings, $text) === null
            && ! ($isTitle && ! $brandAppended && preg_match('/\s[|\-–—]\s([^|\-–—]{2,40})$/u', trim((string) $r['value']), $m) && trim($m[1]) !== $brand)
            && ($duplicate === '' || ! str_contains(mb_strtolower($duplicate), mb_strtolower(trim((string) $r['value'])))));
        $reused = ! empty($result['reused']) ? ['reused' => true] : [];

        $value = self::persianLetters(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($result['value'] ?? '')))), $language);

        if ($value === '') {
            throw new RuntimeException('The AI did not produce usable text; please try again.');
        }

        if ($problem = $this->proposalProblem($value, $issue, $isTitle, $current, $pageTitle, $headings, $text)) {
            throw new RuntimeException($problem.' Nothing was changed.');
        }

        if ($isTitle && $brandAppended) {
            // با « | نام فروشگاه» نباید از ۶۰ بگذرد
            return ['field' => $field, 'before' => $current[$field], 'value' => self::fitTitle($value, $titleMax), 'max_length' => $titleMax] + $reused;
        }

        return ['field' => $field, 'before' => $current[$field], 'value' => $isTitle ? self::fitTitle($value, PageAnalyzer::TITLE_MAX) : Str::limit($value, 170, '')] + $reused;
    }

    /**
     * متن پیشنهادی AI قابل اعتماد نیست اگر عددی بسازد که در صفحه نیست («۶۰ گرم» برای نگینی بی‌وزن)، یا وقتی فقط برای
     * کوتاه شدن نوشته شده، دو کلمه‌ی اول عنوان فعلی (معمولاً کلمه‌ی کلیدی صفحه، مثل «سنگ راف») را حذف کند.
     */
    protected function proposalProblem(string $value, SeoAuditIssue $issue, bool $isTitle, array $current, string $pageTitle, string $headings, string $text): ?string
    {
        $digits = fn (string $t) => array_unique(preg_match_all('/\d+(?:\.\d+)?/', strtr($t, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٫' => '.', '/' => '.']), $m) ? $m[0] : []);
        $source = implode(' ', [$pageTitle, $current['meta_title'] ?? '', $current['meta_description'] ?? '', $headings, $text, rawurldecode((string) $issue->page?->url)]);
        if (array_diff($digits($value), $digits($source)) !== []) {
            return 'The suggested text contained a number that is not on the page.';
        }

        if ($isTitle && $issue->code === 'title_long') {
            $norm = fn (string $t) => trim((string) preg_replace('/\s+/u', ' ', strtr(mb_strtolower($t), ['ي' => 'ی', 'ك' => 'ک', "\u{200c}" => ' '])));
            $before = $norm((string) preg_replace('/\s[|\-–—]\s[^|\-–—]+$/u', '', (string) ($current['meta_title'] ?: $pageTitle)));
            // «خرید» یا «قیمت» اول عنوان کلمه‌ی کلیدی نیست؛ دو کلمه‌ی بعدش است
            $lead = implode(' ', array_slice(explode(' ', (string) preg_replace('/^(خرید|قیمت|فروش|بهترین)\s+(و\s+(خرید|قیمت|فروش)\s+)?/u', '', $before)), 0, 2));
            if (mb_strlen($lead) >= 4 && ! str_contains($norm($value), $lead)) {
                return "The shortened title dropped \"{$lead}\" from the start of the title.";
            }
        }

        return null;
    }

    protected function proposeAlts(SeoAuditIssue $issue, Site $site, string $content, WordpressArticle $post): array
    {
        $images = [];
        preg_match_all('/<img\b[^>]*>/i', $content, $matches);

        foreach ($matches[0] as $tag) {
            $src = self::attribute($tag, 'src');
            $alt = self::attribute($tag, 'alt');

            if ($src !== null && ($alt === null || trim($alt) === '')) {
                $images[self::imageKey($src)] = ['src' => $src, 'context' => self::nearbyText($content, $tag)];
            }
        }

        if ($images === []) {
            throw new RuntimeException('The images without alt on this page are not in the post content (they come from the theme, a slider or a widget) and cannot be edited from here; fill in the alt in the WordPress media library.');
        }

        return $this->aiAlts($issue, $site, (string) $post->title, $images);
    }

    /** alt تصاویری که از قالب، محصول یا برگه می‌آیند: از روی صفحه‌ی اسکن‌شده، در کتابخانه‌ی رسانه نوشته می‌شود. */
    protected function proposeMediaAlts(SeoAuditIssue $issue, Site $site, ?array $only = null): array
    {
        $data = (array) $issue->page->data;
        $context = Str::limit(trim((string) ($data['excerpt'] ?? '')), 300);
        $images = [];

        foreach ($only ?? (array) ($issue->details['images'] ?? []) as $src) {
            if (is_string($src) && $src !== '') {
                $images[self::imageKey($src)] = ['src' => $src, 'context' => $context];
            }
        }

        if ($images === []) {
            throw new RuntimeException('No image was found to write alt text for.');
        }

        return $this->aiAlts($issue, $site, (string) ($data['h1'][0] ?? $data['title'] ?? $issue->page->title ?? ''), $images);
    }

    /**
     * فقط تصویرهایی که در کتابخانه‌ی رسانه هستند و alt ندارند به هوش مصنوعی می‌روند. پرسش با alt خالی و بدون force است:
     * alt موجود دست نمی‌خورد و alt خالی خالی می‌ماند، ولی پاسخ برای هر تصویر id و alt فعلی را می‌دهد. اتصال قطع (۴۰۱)
     * هم همین‌جا، قبل از خرج کریدیت، معلوم می‌شود.
     *
     * @return list<string>
     */
    protected function mediaAltTargets(SeoAuditIssue $issue, SiteConnection $connection): array
    {
        $srcs = array_values(array_filter((array) ($issue->details['images'] ?? []), fn ($src) => is_string($src) && $src !== ''));
        $results = (array) ($this->siteSeo->putImageAlts($connection, array_map(fn ($src) => ['url' => $src, 'alt' => ''], $srcs))['results'] ?? []);
        $targets = array_values(array_filter(array_column(array_filter($results, fn ($r) => ! empty($r['id']) && trim((string) ($r['previous'] ?? '')) === ''), 'url'), fn ($u) => in_array($u, $srcs, true)));

        if ($targets === []) {
            $issue->update(['fix' => (array) $issue->fix + ['no_effect' => true]]);

            throw new SeoFixSkippedException('These images already have alt text in the media library or are not in it; the theme or page builder (such as Elementor) writes their alt. Enter the alt text in that widget or in the theme settings. No credits were used.');
        }

        return $targets;
    }

    /** «متن تازه» را خود کاربر خواسته: حافظه نادیده گرفته و جواب نو جایش ذخیره می‌شود. */
    protected function fresh(SeoAuditIssue $issue): bool
    {
        return ! empty($issue->fix['fresh']);
    }

    /**
     * جواب هوش مصنوعی برای این کلید اگر قبلاً (در هر اسکنی) ساخته شده، بدون هوش مصنوعی و بدون کریدیت؛ وگرنه ساخته و برای
     * همیشه ذخیره می‌شود. $usable جواب ذخیره‌شده‌ای را که دیگر به کار نمی‌آید رد می‌کند. جواب از حافظه reused=true دارد.
     *
     * @param  callable(): array  $ask
     * @param  callable(array): bool  $usable
     */
    protected function remembered(SeoAuditIssue $issue, string $key, callable $ask, callable $usable): array
    {
        $site = $issue->audit->site;
        $stored = $this->fresh($issue) ? null : SeoAiAnswer::recall($site->id, $key);
        if ($stored !== null && $usable($stored)) {
            return $stored + ['reused' => true];
        }

        // برای این جا قبلاً یک بار پول داده شده و جواب قبلی به کار نیامد (مثلاً خودش تکراری شد): دوباره نوشتنش رایگان است.
        // «متن تازه» که کاربر خودش می‌خواهد به حافظه نگاه نمی‌کند ($stored خالی است) و حساب می‌شود.
        $result = $stored !== null ? $this->withoutCharge($ask) : (array) $ask();
        if ($usable($result)) {
            SeoAiAnswer::remember($site->id, $key, $result);
        }

        return $result;
    }

    /** هوش مصنوعی بدون کم کردن کریدیت (هزینه‌ی ثبت مصرف به کاربری بسته است که current_ai_user است). */
    protected function withoutCharge(callable $ask): array
    {
        $user = app()->bound('current_ai_user') ? app('current_ai_user') : null;
        app()->offsetUnset('current_ai_user');

        try {
            return (array) $ask();
        } finally {
            if ($user) {
                app()->bind('current_ai_user', fn () => $user);
            }
        }
    }

    /** @param  array<string, array{src: string, context: string}>  $images */
    protected function aiAlts(SeoAuditIssue $issue, Site $site, string $title, array $images): array
    {
        $images = array_slice($images, 0, 30, true);

        // alt هر تصویر یک بار برای کل سایت نوشته می‌شود (همان تصویر در صفحه‌ها و اسکن‌های دیگر دوباره حساب نمی‌شود)
        $alts = [];
        $known = $this->fresh($issue) ? collect() : SeoAiAnswer::where('site_id', $site->id)
            ->whereIn('key_hash', array_map(fn ($key) => sha1('alt|'.$key), array_keys($images)))->get()->keyBy('key_hash');
        foreach ($images as $key => $image) {
            $alt = (string) ($known[sha1('alt|'.$key)]?->value['alt'] ?? '');
            if ($alt !== '') {
                $alts[] = ['key' => $key, 'src' => $image['src'], 'alt' => $alt];
                unset($images[$key]);
            }
        }
        if ($images === []) {
            return ['alts' => $alts, 'reused' => true];
        }

        $language = ContentLanguage::forSite($site);
        $list = [];
        $index = 0;
        $keys = array_keys($images);
        foreach ($images as $image) {
            $list[] = ($index++).') فایل: '.basename((string) parse_url($image['src'], PHP_URL_PATH)).' | متن اطراف: '.$image['context'];
        }

        $result = $this->writer->chat(
            model: $this->modelFor($site),
            system: 'تو متخصص سئوی فارسی هستی. برای هر تصویر یک متن جایگزین (alt) فارسی بنویس: ۵ تا ۱۲ کلمه، توصیف دقیق آنچه احتمالاً در تصویر است با توجه به موضوع نوشته و متن اطراف تصویر؛ کلمه‌ی کلیدی فقط اگر طبیعی است. با «تصویر» یا «عکس» شروع نکن، علامت نقل‌قول نگذار و برای تصاویر مختلف متن تکراری ننویس. فقط از حروف فارسی «ی» و «ک» استفاده کن.',
            user: "عنوان صفحه: {$title}\nآدرس: {$issue->page->url}\n\nتصاویر:\n".implode("\n", $list),
            schemaName: 'seo_audit_image_alts',
            schema: ['type' => 'object', 'additionalProperties' => false, 'required' => ['alts'], 'properties' => ['alts' => [
                'type' => 'array',
                'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['index', 'alt'], 'properties' => ['index' => ['type' => 'integer'], 'alt' => ['type' => 'string']]],
            ]]],
            temperature: 0.4,
            timeout: 120,
            maxTokens: 2000,
            language: $language,
            usageMetadata: ['seo_audit_issue_id' => $issue->id],
        );

        foreach ((array) ($result['alts'] ?? []) as $row) {
            $key = $keys[(int) ($row['index'] ?? -1)] ?? null;
            $alt = self::persianLetters(trim(str_replace(['"', '«', '»'], '', strip_tags((string) ($row['alt'] ?? '')))), $language);

            if ($key !== null && $alt !== '') {
                $alt = Str::limit($alt, 125, '');
                $alts[] = ['key' => $key, 'src' => $images[$key]['src'], 'alt' => $alt];
                SeoAiAnswer::remember($site->id, 'alt|'.$key, ['alt' => $alt]);
            }
        }

        if ($alts === []) {
            throw new RuntimeException('The AI did not produce alt text; please try again.');
        }

        return ['alts' => $alts];
    }

    protected function proposeH1(string $content): array
    {
        $count = preg_match_all('/<h1\b/i', $content);

        if ($count === 0) {
            throw new SeoFixSkippedException('The extra H1 is not in the post content (it comes from the theme or a widget); check the theme settings.');
        }

        return ['count' => $count];
    }

    protected function proposeArabic(string $content, array $meta): array
    {
        $count = 0;
        self::replaceArabicInHtml($content, $count);
        $metaAfter = [];

        foreach ($meta as $key => $value) {
            $fixed = strtr($value, ['ي' => 'ی', 'ك' => 'ک']);
            if ($fixed !== $value) {
                $metaAfter[$key] = ['before' => $value, 'after' => $fixed];
                $count += mb_substr_count($value, 'ي') + mb_substr_count($value, 'ك');
            }
        }

        if ($count === 0) {
            throw new RuntimeException('The Arabic letters are not in the post content or the SEO title/description; they probably come from the post title, the theme or a menu. Fix the post title in WordPress.');
        }

        return ['count' => $count, 'meta' => $metaAfter];
    }

    protected function proposeDimensions(string $content, string $pageUrl): array
    {
        preg_match_all('/<img\b[^>]*>/i', $content, $matches);
        $todo = [];

        foreach ($matches[0] as $tag) {
            $src = self::attribute($tag, 'src');
            if ($src !== null && (self::attribute($tag, 'width') === null || self::attribute($tag, 'height') === null) && ! preg_match('/\.svg($|\?)/i', $src)) {
                $todo[self::imageKey($src)] = PageAnalyzer::absolute($src, $pageUrl);
            }
        }

        if ($todo === []) {
            throw new SeoFixSkippedException('The images without dimensions are not in the post content (they come from the theme).');
        }

        $dimensions = [];
        foreach (array_slice($todo, 0, 40, true) as $key => $url) {
            // آدرس تصویر از متن نوشته می‌آید: فقط اینترنت عمومی، با IP قفل‌شده و فقط ابتدای فایل
            $pin = PublicUrl::pin($url);
            if ($pin === null) {
                continue;
            }

            try {
                $body = Http::withHeaders(['Range' => 'bytes=0-'.(SeoAuditService::IMAGE_HEAD_BYTES - 1)])
                    ->withOptions(['verify' => false, 'allow_redirects' => false, 'curl' => $pin])
                    ->timeout(15)->get($url)->toPsrResponse()->getBody();
                $body->rewind();
                $size = @getimagesizefromstring($body->read(SeoAuditService::IMAGE_HEAD_BYTES));
                if ($size && $size[0] > 0 && $size[1] > 0) {
                    $dimensions[] = ['key' => $key, 'src' => $url, 'width' => $size[0], 'height' => $size[1]];
                }
            } catch (Throwable) {
                // تصویری که باز نشد بی‌تغییر می‌ماند
            }
        }

        if ($dimensions === []) {
            throw new RuntimeException('Could not read the image dimensions (the images did not load).');
        }

        return ['dimensions' => $dimensions];
    }

    // ===============================================================
    //  اعمال و برگرداندن (داخل Job)
    // ===============================================================

    public function apply(SeoAuditIssue $issue): void
    {
        $issue->loadMissing('audit.site');
        $site = $issue->audit->site;
        $fix = (array) $issue->fix;

        if (($fix['via'] ?? null) === 'shopify') {
            $this->applyShopify($issue, $site, $fix);

            return;
        }

        if (($fix['via'] ?? 'wp_post') !== 'wp_post') {
            $connection = $this->siteSeo->connection($site) ?? throw new RuntimeException('The Sevof Connector plugin is not connected.');
            $proposal = (array) ($fix['proposal'] ?? []);

            if ($fix['via'] === 'site') {
                $response = $this->siteSeo->update($connection, (array) ($proposal['values'] ?? []));
            } elseif ($fix['via'] === 'site_media') {
                $response = $this->siteSeo->putImageAlts($connection, array_map(fn (array $a) => ['url' => $a['src'], 'alt' => $a['alt']], (array) ($proposal['alts'] ?? [])));
                $changed = array_filter((array) ($response['results'] ?? []), fn ($r) => ! empty($r['applied']));
                // تصویرها در رسانه از قبل alt دارند یا اصلاً در رسانه نیستند: قالب یا صفحه‌ساز alt را خودش می‌نویسد
                if ($changed === []) {
                    $issue->update(['fix' => $fix + ['no_effect' => true]]);

                    throw new SeoFixSkippedException('These images already have alt text in the media library or are not in it; the theme or page builder (such as Elementor) writes their alt. Enter the alt text in that widget or in the theme settings.');
                }
                $response['previous'] = ['alts' => array_map(fn (array $r) => ['url' => $r['url'], 'alt' => (string) ($r['previous'] ?? '')], $changed)];
            } else {
                $value = trim((string) ($proposal['value'] ?? ''));
                if ($value === '') {
                    throw new RuntimeException('The suggested text is empty.');
                }
                $response = $this->siteSeo->putMeta($connection, (string) $fix['url'], [$fix['type'] => $value]);
            }

            $issue->update(['fix_status' => SeoAuditIssue::FIX_APPLIED, 'fix_error' => null, 'fixed_at' => now(), 'fix' => $fix + ['before' => ['values' => (array) ($response['previous'] ?? [])]]]);
            $this->markSiblings($issue);

            return;
        }
        $post = WordpressArticle::findOrFail($fix['post_id'] ?? 0);
        $connection = $this->posts->connection($site) ?? throw new RuntimeException('WordPress is not connected.');

        // همیشه روی آخرین نسخه‌ی سایت اعمال می‌شود تا ویرایش‌های دیگر (حتی رفع‌های دیگر همین اسکن) پاک نشوند
        $remote = $this->posts->fetch($connection, (int) $post->wp_post_id);
        $content = (string) ($remote['content'] ?? '');
        $currentMeta = ['meta_title' => (string) ($remote['seo']['meta_title'] ?? ''), 'meta_description' => (string) ($remote['seo']['meta_description'] ?? '')];
        [$newContent, $newMeta] = $this->transform($fix['type'], (array) ($fix['proposal'] ?? []), $content, $currentMeta);

        if ($newContent === $content && $newMeta === []) {
            throw new RuntimeException('There is nothing left to change on the site; this issue was probably already fixed.');
        }

        $result = $this->posts->update($connection, (int) $post->wp_post_id, ['content' => $newContent, 'expected_modified' => (string) ($remote['modified'] ?? '')] + $newMeta);
        $this->assertOk($result);

        $issue->update([
            'fix_status' => SeoAuditIssue::FIX_APPLIED,
            'fix_error' => null,
            'fixed_at' => now(),
            'fix' => $fix + ['before' => ['content' => $content, 'meta' => array_intersect_key($currentMeta, $newMeta)], 'remote_modified' => (string) ($result['body']['modified'] ?? '')],
        ]);
        $post->update(['modified_at' => now()]);
        $this->markSiblings($issue);
    }

    /**
     * Applies to the Shopify store, always on the latest state of the API resource.
     * Alt text is only written for images without one; each field's previous value is kept for reverting.
     */
    protected function applyShopify(SeoAuditIssue $issue, Site $site, array $fix): void
    {
        $connection = $this->shopify->connection($site) ?? throw new RuntimeException('The Shopify store is not connected; reconnect it in the site settings.');
        $target = (array) $fix['target'];
        $type = (string) $fix['type'];
        $proposal = (array) ($fix['proposal'] ?? []);
        $entity = $this->shopify->read($connection, $target);
        $meta = ['meta_title' => $entity['seo_title'], 'meta_description' => $entity['seo_description']];
        $seoKey = ['meta_title' => 'seo_title', 'meta_description' => 'seo_description'];
        $fields = [];
        $before = [];
        $images = [];

        if (in_array($type, ['meta_title', 'meta_description'], true)) {
            $value = trim((string) ($proposal['value'] ?? ''));
            if ($value === '') {
                throw new RuntimeException('The suggested text is empty.');
            }
            $fields[$seoKey[$type]] = $value;
            $before[$seoKey[$type]] = $entity[$seoKey[$type]];
        } elseif ($type === 'image_alt') {
            $wanted = [];
            foreach ((array) ($proposal['alts'] ?? []) as $row) {
                $wanted[self::fileName((string) $row['src'])] = (string) $row['alt'];
            }

            // تصویرهای محصول (گالری) یا تصویر دسته/برند
            foreach ($entity['images'] as $image) {
                $alt = $wanted[self::fileName($image['url'])] ?? null;
                if ($alt === null || trim($image['alt']) !== '') {
                    continue;
                }
                if ($image['id'] !== null) {
                    $images[$image['id']] = ['before' => $image['alt'], 'after' => $alt];
                } else {
                    $fields['image_alt'] = $alt;
                    $before['image_alt'] = $image['alt'];
                }
            }

            // تصویرهای داخل توضیحات و نقد و بررسی محصول یا متن برگه
            foreach ($entity['contents'] as $field => $old) {
                [$content] = $this->transform('image_alt', $proposal, $old, $meta);
                if ($content !== $old) {
                    $fields[$field] = $content;
                    $before[$field] = $old;
                }
            }

            if ($fields === [] && $images === []) {
                $issue->update(['fix' => $fix + ['no_effect' => true]]);

                throw new SeoFixSkippedException('These images already have alt text in Shopify or are not part of the product or page text (banner, logo or theme slider); set their alt text in the Shopify theme editor.');
            }
        } else {
            if ($entity['contents'] === []) {
                throw new RuntimeException('This page has no text to edit in Shopify.');
            }
            $newMeta = [];
            foreach ($entity['contents'] as $field => $old) {
                [$content, $newMeta] = $this->transform($type, $proposal, $old, $meta);
                if ($content !== $old) {
                    $fields[$field] = $content;
                    $before[$field] = $old;
                }
            }
            if ($fields === [] && $newMeta === []) {
                // it comes from the Shopify theme (like the logo), not from the page text; not retried
                $issue->update(['fix' => $fix + ['no_effect' => true]]);

                throw new SeoFixSkippedException('This is not in the text of this page; it comes from the Shopify theme (like the logo or a banner) and the API cannot change it.');
            }
            foreach ($newMeta as $key => $value) {
                $fields[$seoKey[$key]] = $value;
                $before[$seoKey[$key]] = $entity[$seoKey[$key]];
            }
        }

        $this->shopify->update($connection, $target, $fields);
        foreach ($images as $id => $alt) {
            $this->shopify->updateProductImageAlt($connection, (string) $id, $alt['after']);
        }

        $issue->update([
            'fix_status' => SeoAuditIssue::FIX_APPLIED,
            'fix_error' => null,
            'fixed_at' => now(),
            'fix' => $fix + ['before' => ['fields' => $before, 'images' => array_map(fn ($a) => $a['before'], $images)]],
        ]);
        $this->markSiblings($issue);
    }

    /** نام فایل تصویر بدون اندازه و پارامتر؛ آدرس API و آدرس صفحه‌ی فروشگاه (با ?size=) یکی می‌شوند. */
    protected static function fileName(string $src): string
    {
        return basename(self::imageKey($src));
    }

    /** ایرادهای دیگری که همین تغییر رفعشان کرد (مثلاً «عنوان کوتاه» و «عنوان بدون برند» یک صفحه). */
    protected function markSiblings(SeoAuditIssue $issue): void
    {
        $key = self::changeKey($issue);

        $issue->audit->issues()->whereKeyNot($issue->id)->whereNull('fix_status')
            ->when(! str_starts_with($key, 'site|'), fn ($q) => $q->where('seo_audit_page_id', $issue->seo_audit_page_id))
            ->get()
            ->filter(fn (SeoAuditIssue $other) => self::changeKey($other) === $key)
            ->each(fn (SeoAuditIssue $other) => $other->update(['fix_status' => SeoAuditIssue::FIX_APPLIED, 'fixed_at' => now(), 'fix' => array_filter(['type' => $issue->fix['type'] ?? null, 'covered_by' => $issue->id, 'max_length' => $issue->fix['proposal']['max_length'] ?? null])]));
    }

    /** ایرادهایی که با این تغییر رفع شده بودند، بعد از برگرداندن دوباره باز می‌شوند. */
    protected function reopenSiblings(SeoAuditIssue $issue): void
    {
        $issue->audit->issues()->where('fix_status', SeoAuditIssue::FIX_APPLIED)->get()
            ->filter(fn (SeoAuditIssue $other) => ($other->fix['covered_by'] ?? null) === $issue->id)
            ->each(fn (SeoAuditIssue $other) => $other->update(['fix_status' => null, 'fix' => null, 'fixed_at' => null]));
    }

    public function revert(SeoAuditIssue $issue): void
    {
        $issue->loadMissing('audit.site');
        $fix = (array) $issue->fix;

        if (($fix['via'] ?? null) === 'shopify') {
            $connection = $this->shopify->connection($issue->audit->site) ?? throw new RuntimeException('The Shopify store is not connected.');
            $fields = (array) ($fix['before']['fields'] ?? []);
            $images = (array) ($fix['before']['images'] ?? []);

            if ($fields === [] && $images === []) {
                throw new RuntimeException('The previous version of this change was not saved.');
            }

            // an empty SEO title/description clears it, so the theme falls back to the resource title/description
            $this->shopify->update($connection, (array) $fix['target'], $fields);
            foreach ($images as $id => $alt) {
                $this->shopify->updateProductImageAlt($connection, (string) $id, (string) $alt);
            }
            $issue->update(['fix_status' => SeoAuditIssue::FIX_REVERTED, 'fix_error' => null]);
            $this->reopenSiblings($issue);

            return;
        }

        if (($fix['via'] ?? 'wp_post') !== 'wp_post') {
            $connection = $this->siteSeo->connection($issue->audit->site) ?? throw new RuntimeException('The Sevof Connector plugin is not connected.');
            $before = (array) ($fix['before']['values'] ?? []);

            if ($before === []) {
                throw new RuntimeException('The previous version of this change was not saved.');
            }

            match ($fix['via']) {
                'site' => $this->siteSeo->update($connection, $before),
                'site_media' => $this->siteSeo->putImageAlts($connection, (array) ($before['alts'] ?? []), force: true),
                default => $this->siteSeo->putMeta($connection, (string) $fix['url'], $before),
            };
            $issue->update(['fix_status' => SeoAuditIssue::FIX_REVERTED, 'fix_error' => null]);
            $this->reopenSiblings($issue);

            return;
        }
        $post = WordpressArticle::findOrFail($fix['post_id'] ?? 0);
        $connection = $this->posts->connection($issue->audit->site) ?? throw new RuntimeException('WordPress is not connected.');
        $before = (array) ($fix['before'] ?? []);

        if (($before['content'] ?? '') === '' || empty($fix['remote_modified'])) {
            throw new RuntimeException('The previous version of this change was not saved.');
        }

        $result = $this->posts->update($connection, (int) $post->wp_post_id, ['content' => (string) $before['content'], 'expected_modified' => (string) $fix['remote_modified']] + (array) ($before['meta'] ?? []));
        $this->assertOk($result);

        $issue->update(['fix_status' => SeoAuditIssue::FIX_REVERTED, 'fix_error' => null]);
        $post->update(['modified_at' => now()]);
        $this->reopenSiblings($issue);
    }

    /**
     * تغییر پیشنهادی روی آخرین متن سایت.
     *
     * @return array{0: string, 1: array<string, string>} متن جدید و فیلدهای متای تغییرکرده
     */
    public function transform(string $type, array $proposal, string $content, array $currentMeta): array
    {
        switch ($type) {
            case 'meta_title':
            case 'meta_description':
                $value = trim((string) ($proposal['value'] ?? ''));

                return [$content, $value !== '' && $value !== $currentMeta[$type] ? [$type => $value] : []];

            case 'image_alt':
                $alts = array_column((array) ($proposal['alts'] ?? []), 'alt', 'key');

                return [self::mapImages($content, function (string $tag, string $key) use ($alts) {
                    $alt = self::attribute($tag, 'alt');

                    return isset($alts[$key]) && ($alt === null || trim($alt) === '') ? self::setAttribute($tag, 'alt', $alts[$key]) : $tag;
                }), []];

            case 'image_dimensions':
                $sizes = [];
                foreach ((array) ($proposal['dimensions'] ?? []) as $row) {
                    $sizes[$row['key']] = $row;
                }

                return [self::mapImages($content, function (string $tag, string $key) use ($sizes) {
                    if (! isset($sizes[$key]) || (self::attribute($tag, 'width') !== null && self::attribute($tag, 'height') !== null)) {
                        return $tag;
                    }
                    $width = self::attribute($tag, 'width');
                    // اگر فقط عرض داده شده، ارتفاع به همان نسبت
                    $w = $width !== null && ctype_digit($width) ? (int) $width : $sizes[$key]['width'];
                    $h = (int) round($w * $sizes[$key]['height'] / max(1, $sizes[$key]['width']));

                    return self::setAttribute(self::setAttribute($tag, 'width', (string) $w), 'height', (string) $h);
                }), []];

            case 'h1_demote':
                $content = preg_replace(['/<h1\b/i', '/<\/h1>/i'], ['<h2', '</h2>'], $content);
                // بلوک هدینگ گوتنبرگ هم باید سطحش عوض شود تا ویرایشگر خطای «بلوک نامعتبر» ندهد
                $content = preg_replace_callback('/<!--\s*wp:heading\s*(\{[^}]*\})\s*-->/', function ($m) {
                    $attrs = json_decode($m[1], true);
                    if (is_array($attrs) && ($attrs['level'] ?? null) === 1) {
                        $attrs['level'] = 2;

                        return '<!-- wp:heading '.json_encode($attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).' -->';
                    }

                    return $m[0];
                }, (string) $content);

                return [(string) $content, []];

            case 'arabic_chars':
                $count = 0;
                $meta = [];
                foreach ($currentMeta as $key => $value) {
                    $fixed = strtr($value, ['ي' => 'ی', 'ك' => 'ک']);
                    if ($fixed !== $value && isset($proposal['meta'][$key])) {
                        $meta[$key] = $fixed;
                    }
                }

                return [self::replaceArabicInHtml($content, $count), $meta];
        }

        throw new RuntimeException('Unknown fix type.');
    }

    protected function assertOk(array $result): void
    {
        if ($result['ok'] ?? false) {
            return;
        }

        if (($result['status_code'] ?? 0) === 409) {
            throw new RuntimeException('This post was just edited in WordPress; nothing was done so those edits are not lost. Please try again.');
        }

        throw new (SiteUnreachableException::matches($result) ? SiteUnreachableException::class : RuntimeException::class)('Saving to the site failed: '.Str::limit((string) ($result['message'] ?? 'unknown error'), 300));
    }

    // ===============================================================
    //  راهنمای هوش مصنوعی (برای همه‌ی ایرادها، حتی آن‌هایی که رفع خودکار ندارند)
    // ===============================================================

    public function startAdvice(SeoAuditIssue $issue, Site $site): void
    {
        if (($issue->advice['status'] ?? null) === 'ready') {
            return;
        }

        // هر اسکن ردیف‌های تازه می‌سازد؛ راهنمای همین ایراد همین صفحه یک بار برای همیشه حساب می‌شود
        if ($stored = SeoAiAnswer::recall($site->id, self::adviceKey($issue))) {
            $issue->update(['advice' => $stored]);

            return;
        }
        $url = $issue->page?->url;
        $previous = SeoAuditIssue::whereIn('seo_audit_id', SeoAudit::where('site_id', $site->id)->select('id'))
            ->whereKeyNot($issue->id)->where('code', $issue->code)->where('created_at', '>', now()->subDays(30))
            ->when($url, fn ($q) => $q->whereHas('page', fn ($p) => $p->where('url', $url)), fn ($q) => $q->whereNull('seo_audit_page_id'))
            ->whereNotNull('advice')->latest('id')->limit(20)->get()
            ->first(fn (SeoAuditIssue $old) => ($old->advice['status'] ?? null) === 'ready');
        if ($previous) {
            $issue->update(['advice' => $previous->advice]);
            SeoAiAnswer::remember($site->id, self::adviceKey($issue), $previous->advice);

            return;
        }

        if (! $this->subscriptions->hasAvailableCredit($site->user ?? throw new RuntimeException('Site owner not found.'))) {
            throw new InsufficientCreditException('The AI guide needs an active plan with credits. Finding issues is always free.');
        }

        $issue->update(['advice' => ['status' => 'generating']]);
        SeoAuditFixJob::dispatch($issue->id, 'advise');
    }

    /** راهنمای دقیق و مخصوص همین صفحه: چرا مهم است، قدم‌های رفع در وردپرس و کد آماده در صورت نیاز. */
    public function advise(SeoAuditIssue $issue): void
    {
        $issue->loadMissing('page', 'audit.site.user');
        $site = $issue->audit->site;
        $user = $site->user;

        if (! $this->subscriptions->hasAvailableCredit($user)) {
            throw new InsufficientCreditException('You do not have enough credits.');
        }

        app()->bind('current_ai_user', fn () => $user);
        $meta = IssueCatalog::get($issue->code);
        $page = $issue->page;
        $data = (array) ($page?->data ?? []);
        $availability = $this->availability($issue, $site);

        $pageInfo = $page ? array_filter([
            'آدرس' => $page->url,
            'آدرس نهایی' => $page->final_url !== $page->url ? $page->final_url : null,
            'کد پاسخ' => $page->status_code,
            'زمان پاسخ (ms)' => $page->load_ms,
            'عنوان' => $data['title'] ?? null,
            'توضیحات متا' => $data['meta_description'] ?? null,
            'H1' => isset($data['h1']) ? implode(' | ', $data['h1']) : null,
            'هدینگ‌ها' => isset($data['headings']) ? implode(' / ', array_map(fn ($h) => 'H'.$h['level'].' '.$h['text'], array_slice($data['headings'], 0, 15))) : null,
            'تعداد کلمات' => $data['word_count'] ?? null,
            'canonical' => isset($data['canonicals']) ? implode(' ', $data['canonicals']) : null,
            'robots' => $data['robots'] ?? null,
            'Schema' => isset($data['schema']['types']) ? implode(', ', $data['schema']['types']) : null,
            'عمق از صفحه‌ی اصلی' => $page->depth,
            'لینک‌های داخلی ورودی' => $page->inlinks,
        ], fn ($v) => $v !== null && $v !== '') : [];

        $context = "ایراد: {$meta['title']} (کد {$issue->code}، شدت {$meta['severity']})\nتوضیح کلی: {$meta['description']}\n"
            .($meta['how'] ? "راه رفع عمومی: {$meta['how']}\n" : '')
            ."سایت: {$site->domain} (".($site->shopifyConnection?->isConnected() ? 'Shopify store connected to Sevof' : ($site->connection?->isConnected() ? 'WordPress connected to Sevof' : 'CMS connection unknown')).")\n"
            .($availability['fixable'] ? "This issue has an automatic fix button in Sevof; mention it in the first step.\n" : '')
            ."\nاطلاعات صفحه:\n".implode("\n", array_map(fn ($k, $v) => "- {$k}: ".Str::limit((string) $v, 400), array_keys($pageInfo), $pageInfo))
            ."\n\nجزئیات ایراد (JSON):\n".Str::limit(json_encode($issue->details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 2500);

        $result = $this->writer->chat(
            model: $this->modelFor($site),
            system: 'تو متخصص ارشد سئوی فنی، وردپرس و Shopify هستی و به صاحب یک سایت فارسی‌زبان که برنامه‌نویس نیست کمک می‌کنی. فقط درباره‌ی همین ایراد و همین صفحه حرف بزن و از داده‌های داده‌شده (آدرس‌ها، مقادیر فعلی، زنجیره‌ها) مستقیم استفاده کن؛ کلی‌گویی نکن. '
                .'summary: دو یا سه جمله که دقیقاً بگوید در این صفحه چه مشکلی هست و چه اثری روی گوگل و کاربر دارد. '
                .'steps: ۳ تا ۷ قدم عملی و دقیق به ترتیب، با مسیر دقیق منوها در وردپرس/Yoast/Rank Math/هاست یا پنل ادمین Shopify، هر کدام که سایت دارد (مثلاً «پیشخوان ← تنظیمات ← خواندن»)؛ اگر مقدار پیشنهادی لازم است (عنوان، توضیح، آدرس مقصد ریدایرکت) خودش را بنویس. '
                .'code: اگر رفع به کد نیاز دارد (قانون ریدایرکت .htaccess یا Nginx، JSON-LD کامل Schema، خطوط robots.txt، متاتگ) کد کامل و آماده‌ی کپی بنویس، وگرنه رشته‌ی خالی. code_language یکی از htaccess, nginx, json, html, robots, php یا خالی. '
                .'impact: high/medium/low بر اساس اثر واقعی روی رتبه و ترافیک این صفحه. ادعای نادرست یا عددی که در داده نیست ننویس. فقط از حروف فارسی «ی» و «ک» استفاده کن.',
            user: $context,
            schemaName: 'seo_audit_advice',
            schema: ['type' => 'object', 'additionalProperties' => false, 'required' => ['summary', 'impact', 'steps', 'code', 'code_language'], 'properties' => [
                'summary' => ['type' => 'string'],
                'impact' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                'steps' => ['type' => 'array', 'items' => ['type' => 'string']],
                'code' => ['type' => 'string'],
                'code_language' => ['type' => 'string'],
            ]],
            temperature: 0.3,
            timeout: 120,
            maxTokens: 1800,
            language: ContentLanguage::forSite($site),
            usageMetadata: ['seo_audit_issue_id' => $issue->id],
        );

        $steps = array_values(array_filter(array_map(fn ($s) => trim(strip_tags((string) $s)), (array) ($result['steps'] ?? []))));

        if (trim((string) ($result['summary'] ?? '')) === '' || $steps === []) {
            throw new RuntimeException('The AI did not produce a usable guide; please try again.');
        }

        $issue->update(['advice' => $advice = [
            'status' => 'ready',
            'summary' => trim(strip_tags((string) $result['summary'])),
            'impact' => in_array($result['impact'] ?? '', ['high', 'medium', 'low'], true) ? $result['impact'] : 'medium',
            'steps' => array_slice($steps, 0, 8),
            'code' => Str::limit(trim((string) ($result['code'] ?? '')), 6000, ''),
            'code_language' => Str::limit(trim((string) ($result['code_language'] ?? '')), 20, ''),
        ]]);
        SeoAiAnswer::remember($site->id, self::adviceKey($issue), $advice);
    }

    /**
     * عنوان بلندتر از سقف (مثلاً هوش مصنوعی « | نام کامل شرکت» را هم آورده): اول بخش‌های آخرِ « | …» برداشته می‌شوند،
     * بعد اگر هنوز بلند است سر یک کلمه بریده می‌شود. عنوان «حل‌شده» نباید خودش «عنوان خیلی بلند» بگیرد.
     */
    public static function fitTitle(string $value, int $max): string
    {
        while (mb_strlen($value) > $max && ($at = mb_strrpos($value, ' | ')) !== false && $at > 0) {
            $value = trim(mb_substr($value, 0, $at));
        }
        if (mb_strlen($value) > $max) {
            $cut = mb_substr($value, 0, $max + 1);
            $value = (string) preg_replace('/[\s\-–|،,:؛]+$/u', '', mb_substr($cut, 0, (int) (mb_strrpos($cut, ' ') ?: $max)));
        }

        return $value;
    }

    public static function metaKey(SeoAuditIssue $issue, string $field): string
    {
        return 'meta|'.$field.'|'.PageAnalyzer::comparable($issue->page->final_url ?? $issue->page->url);
    }

    public static function adviceKey(SeoAuditIssue $issue): string
    {
        return 'advice|'.$issue->code.'|'.($issue->page ? PageAnalyzer::comparable($issue->page->final_url ?? $issue->page->url) : 'site');
    }

    /** مدل متنی همه‌ی رفع‌ها و راهنمای سئو دکتر (همان که برای تخمین کردیت هم استفاده می‌شود). gpt-5-mini با reasoning هزینه را چند برابر می‌کرد. */
    public function modelFor(Site $site): string
    {
        return ChatModelResolver::FREE_API_MODEL;
    }

    // ===============================================================
    //  ابزارهای HTML
    // ===============================================================

    /** کلید یک تصویر: مسیر فایل بدون پسوند اندازه‌ی وردپرس (‎-300x200) و بدون query. */
    public static function imageKey(string $src): string
    {
        $path = rawurldecode((string) parse_url(html_entity_decode($src), PHP_URL_PATH));

        return strtolower((string) preg_replace('/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $path));
    }

    public static function attribute(string $tag, string $name): ?string
    {
        if (preg_match('/\s'.preg_quote($name, '/').'\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m)) {
            return html_entity_decode($m[2] !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return null;
    }

    public static function setAttribute(string $tag, string $name, string $value): string
    {
        $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $pattern = '/\s'.preg_quote($name, '/').'\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i';

        if (preg_match($pattern, $tag)) {
            return (string) preg_replace($pattern, ' '.$name.'="'.addcslashes($escaped, '\\$').'"', $tag, 1);
        }

        // ‎alt بدون مقدار (<img alt src=..>)
        $tag = (string) preg_replace('/\s'.preg_quote($name, '/').'(?=[\s>\/])/i', '', $tag, 1);

        return (string) preg_replace('/^<img\b/i', '<img '.$name.'="'.addcslashes($escaped, '\\$').'"', $tag, 1);
    }

    protected static function mapImages(string $content, callable $callback): string
    {
        return (string) preg_replace_callback('/<img\b[^>]*>/i', function ($m) use ($callback) {
            $src = self::attribute($m[0], 'src');

            return $src === null ? $m[0] : $callback($m[0], self::imageKey($src));
        }, $content);
    }

    /** «ي/ك» فقط در متن (نه در تگ‌ها، آدرس‌ها، کامنت‌های گوتنبرگ یا شورت‌کدها). */
    public static function replaceArabicInHtml(string $content, int &$count): string
    {
        $parts = preg_split('/(<!--.*?-->|<[^>]*>|\[[^\]]*\])/s', $content, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $index => $part) {
            if ($index % 2 === 0 && $part !== '') {
                $count += mb_substr_count($part, 'ي') + mb_substr_count($part, 'ك');
                $parts[$index] = strtr($part, ['ي' => 'ی', 'ك' => 'ک']);
            }
        }

        return implode('', $parts);
    }

    protected static function persianLetters(string $text, string $language): string
    {
        return ContentLanguage::isPersian($language) ? strtr($text, ['ي' => 'ی', 'ك' => 'ک']) : $text;
    }

    protected static function nearbyText(string $content, string $tag): string
    {
        $position = strpos($content, $tag);
        $before = $position === false ? '' : substr($content, max(0, $position - 600), min(600, $position));
        $after = $position === false ? '' : substr($content, $position + strlen($tag), 400);
        $caption = self::attribute($tag, 'title') ?? '';
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags(mb_convert_encoding($before.' … '.$after, 'UTF-8', 'UTF-8'))));

        return Str::limit(trim($caption.' '.$text), 300);
    }

    /** خلاصه‌ی وضعیت رفع برای API. */
    public static function present(SeoAuditIssue $issue): ?array
    {
        if ($issue->fix_status === null) {
            return null;
        }

        $fix = (array) $issue->fix;

        return [
            'status' => $issue->fix_status,
            'type' => $fix['type'] ?? null,
            'proposal' => $fix['proposal'] ?? null,
            'error' => $issue->fix_error,
            'fixed_at' => $issue->fixed_at?->toIso8601String(),
            'can_revert' => $issue->fix_status === SeoAuditIssue::FIX_APPLIED && (! empty($fix['before']['content']) || ! empty($fix['before']['values'])),
            'covered_by' => $fix['covered_by'] ?? null,
        ];
    }
}
