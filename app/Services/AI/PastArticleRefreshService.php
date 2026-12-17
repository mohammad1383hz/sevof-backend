<?php

namespace App\Services\AI;

use App\Exceptions\InsufficientCreditException;
use App\Jobs\GenerateArticleRefreshJob;
use App\Models\AgentSetting;
use App\Models\ArticleRefresh;
use App\Models\Banner;
use App\Models\Site;
use App\Models\SiteConnection;
use App\Models\WordpressArticle;
use App\Services\SearchConsoleInsightsService;
use App\Services\SubscriptionService;
use App\Services\TokenUsageService;
use App\Services\Wp\PastPostsService;
use App\Services\SeoAudit\SeoAuditFixService;
use App\Support\AutopilotScheduleText;
use App\Support\ContentAudit;
use App\Support\ContentLanguage;
use App\Support\PageUrl;
use App\Support\PersianText;
use App\Support\PostHtml;
use App\Support\RefreshBlocks;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * «آپدیت مقاله‌های گذشته»: به‌روزرسانی پست‌های قدیمی خود سایت (نه ساخته‌ی Sevof) روی HTML خام وردپرس.
 * همان موتور ویرایش پاراگرافی (یک فراخوانی AI)، مهارت نوشتن و حساب کریدیت مقاله‌های Sevof؛ تفاوت‌ها:
 * - متن از افزونه خوانده و به آن نوشته می‌شود (نه از جدول مقاله‌ها)
 * - تصویر، ویدیو، جدول، شورت‌کد، نشانه‌های ویرایشگر و آدرس لینک‌ها قبل از AI قفل می‌شوند
 * - اگر پست بعد از خواندن در وردپرس ویرایش شده باشد، روی آن نوشته نمی‌شود
 * - بدون داده‌ی سرچ کنسول هم کار می‌کند (بهبود بر اساس موضوع عنوان)
 */
class PastArticleRefreshService extends ArticleRefreshService
{
    /** سقف تصویرهای بدون alt در یک به‌روزرسانی (کنترل طول پرامپت و خروجی). */
    protected const MAX_ALT_IMAGES = 15;

    /** کلاس خط «آخرین به‌روزرسانی» تا آپدیت بعدی همان خط را تازه کند، نه خط دوم بسازد. */
    protected const UPDATED_CLASS = 'yx-updated';

    /** جای بنر در متن؛ افزونه (۱.۱۵.۰ به بعد) آن را با خود بنر عوض می‌کند و نسخه‌ی قدیمی نادیده‌اش می‌گیرد. */
    public const BANNER_MARK = '<!--sevof-banner-->';

    /** پیام فارسی برای پستی که با صفحه‌ساز ساخته شده یا ویرایشش امن نیست. */
    public const NOT_EDITABLE_MESSAGES = [
        // افزونه‌ی زیر ۱.۱۳.۰ همه‌ی پست‌های المنتوری را این‌طور گزارش می‌کند
        'elementor' => 'This article was built with Elementor; update the Sevof Connector plugin to version 1.1.0 or later so its text can be updated.',
        'elementor_no_text' => 'This article was built with Elementor but has no "Text Editor" or "Heading" widget that can be updated.',
        'divi' => 'این مقاله با صفحه‌ساز دیوی ساخته شده و از اینجا ویرایش نمی‌شود.',
        'wpbakery' => 'این مقاله با صفحه‌ساز WPBakery ساخته شده و از اینجا ویرایش نمی‌شود.',
        'beaver' => 'این مقاله با صفحه‌ساز Beaver ساخته شده و از اینجا ویرایش نمی‌شود.',
        'oxygen' => 'این مقاله با صفحه‌ساز Oxygen ساخته شده و از اینجا ویرایش نمی‌شود.',
        'bricks' => 'این مقاله با صفحه‌ساز Bricks ساخته شده و از اینجا ویرایش نمی‌شود.',
        'thrive' => 'این مقاله با Thrive ساخته شده و از اینجا ویرایش نمی‌شود.',
        'betheme' => 'This article was built with the BeTheme page builder and has no editable text section.',
        'empty' => 'این مقاله متنی برای به‌روزرسانی ندارد.',
        'too_large' => 'این مقاله برای به‌روزرسانی خودکار بیش از حد بزرگ است.',
    ];

    public function __construct(
        ArticleWriterService $writer,
        SearchConsoleInsightsService $insights,
        SubscriptionService $subscriptions,
        TokenUsageService $tokenUsage,
        protected PastPostsService $posts,
    ) {
        parent::__construct($writer, $insights, $subscriptions, $tokenUsage);
    }

    public static function notEditableMessage(?string $reason): string
    {
        return self::NOT_EDITABLE_MESSAGES[$reason] ?? 'این مقاله از اینجا قابل ویرایش نیست.';
    }

    public function startForPost(WordpressArticle $post, string $trigger = ArticleRefresh::TRIGGER_MANUAL, ?string $instructions = null): ArticleRefresh
    {
        $site = $post->site;
        $user = $site?->user;

        if (! $site || ! $user || ! $this->posts->connection($site)) {
            throw new RuntimeException('WordPress site is not connected; connect WordPress first.');
        }

        if ($post->managed !== false) {
            throw new RuntimeException('This post isn\'t in the site\'s past-articles list. Reload the list from the site.');
        }

        if ($post->editable === false) {
            throw new RuntimeException(self::notEditableMessage($post->not_editable_reason));
        }

        if (ArticleRefresh::where('wordpress_article_id', $post->id)->whereIn('status', ArticleRefresh::OPEN_STATUSES)->exists()) {
            throw new RuntimeException('An update for this article is already in progress.');
        }

        if (! $this->subscriptions->hasAvailableCredit($user)) {
            throw new InsufficientCreditException('You don\'t have enough credit to update the article. Please renew your plan.');
        }

        $hash = PageUrl::hash($post->url);
        $metrics = $hash ? ($this->insights->pageMetrics($site)->get($hash) ?? []) : [];
        $reason = $metrics !== [] ? ($this->insights->refreshReason($metrics)['reason'] ?? ArticleRefresh::REASON_MANUAL) : ArticleRefresh::REASON_MANUAL;

        $refresh = ArticleRefresh::create([
            'site_id' => $site->id,
            'source' => ArticleRefresh::SOURCE_WP_POST,
            'article_id' => null,
            'wordpress_article_id' => $post->id,
            'status' => ArticleRefresh::STATUS_QUEUED,
            'trigger' => $trigger,
            'reason' => $reason,
            'instructions' => $instructions,
            'metrics' => $metrics !== [] ? $metrics + ['potential_clicks' => $this->insights->refreshReason($metrics)['potential_clicks'] ?? null] : null,
            'queries' => $hash ? $this->insights->queriesForPage($site, $hash, self::MAX_QUERIES)->all() : [],
        ]);

        GenerateArticleRefreshJob::dispatch($refresh->id)->onConnection($trigger === ArticleRefresh::TRIGGER_AGENT ? 'redis-background' : null);

        return $refresh;
    }

    /**
     * تخمین کریدیت از روی تعداد کلمه (متن کامل هنوز خوانده نشده).
     *
     * @return array{min:int, max:int}
     */
    public function estimateForWords(string $textModel, int $words): array
    {
        return $this->estimateForChars($textModel, max(600, $words * 6));
    }

    public function generate(ArticleRefresh $refresh): void
    {
        $post = $refresh->wordpressArticle()->with('site.user')->firstOrFail();
        $site = $post->site;
        $user = $site->user;

        $this->begin($refresh, $site, $user);
        $this->setStage($refresh, self::STAGE_READING);

        $connection = $this->posts->connection($site) ?? throw new RuntimeException('WordPress site is not connected.');
        $remote = $this->posts->fetch($connection, (int) $post->wp_post_id);

        // قبل از هر هزینه‌ای: پستی که ویرایشش امن نیست، اصلاً به AI نمی‌رسد
        if (empty($remote['editable'])) {
            $post->update(['editable' => false, 'not_editable_reason' => $remote['not_editable_reason'] ?? null]);

            throw new RuntimeException(self::notEditableMessage($remote['not_editable_reason'] ?? null));
        }

        $seoPlugin = $remote['seo']['plugin'] ?? null;
        $sections = PostHtml::split((string) ($remote['content'] ?? ''));

        $refresh->update(['before' => [
            'content' => (string) $remote['content'],
            'modified' => (string) $remote['modified'],
            'seo_plugin' => $seoPlugin,
            // افزونه‌ی قدیمی این را برنمی‌گرداند؛ برگرداندن یعنی پاک کردن اسکیمایی که Sevof گذاشته
            'faq_schema' => (string) ($remote['faq_schema'] ?? ''),
            // عنوان/توضیح گوگل فقط وقتی افزونه‌ی سئو هست که بشود نوشت و دوباره برگرداند
            'meta' => ($seoPlugin ? [
                'meta_title' => (string) ($remote['seo']['meta_title'] ?? ''),
                'meta_description' => (string) ($remote['seo']['meta_description'] ?? ''),
            ] : []) + ['title' => (string) ($remote['title'] ?? $post->title)],
            'sections' => array_map(fn (array $s) => ['id' => $s['id'], 'type' => $s['type'], 'heading' => $s['heading'], 'content' => $s['html']], $sections),
        ]]);

        $documentSections = array_map(function (array $s) {
            [$masked, $map] = PostHtml::mask($s['html']);

            return [
                'id' => $s['id'],
                'type' => $s['type'],
                'heading' => $s['heading'],
                'masked' => $masked,
                'restore' => fn (string $text) => PostHtml::restore($text, $map),
            ];
        }, $sections);

        $beforeMeta = $refresh->before['meta'];
        $context = $this->seoContext(
            $site,
            $post->url,
            (string) $post->title,
            null,
            array_column($sections, 'heading'),
            (string) $remote['content'],
            RefreshBlocks::HTML,
            $post->modified_at ?? $post->published_at,
            (array) $refresh->queries,
            $this->posts->storeAudit($post, $remote, $site->domain),
        ) + ['images' => $this->imagesWithoutAlt($refresh->before['sections'])];
        $result = $this->proposeEdits(
            $refresh,
            ['title' => $beforeMeta['title'], 'focus_keyword' => null, 'meta_title' => $beforeMeta['meta_title'] ?? null, 'meta_description' => $beforeMeta['meta_description'] ?? null],
            $documentSections,
            RefreshBlocks::HTML,
            $this->textModelForUser($user),
            $context,
        );

        $aiEdits = collect($result['sections'])->sum(fn (array $s) => count($s['edits'] ?? []));
        [$result, $titleMeta] = $this->updateYears($result, $refresh->before['sections'], RefreshBlocks::HTML, $beforeMeta['title']);
        $result = $this->codeFixes($result, $refresh->before['sections'], $context['images']);
        $result['sections'] = self::matchTagAttributes($result['sections'], $refresh->before['sections']);
        $result = $this->withBanner($result, $site, $refresh->before['sections']);

        // تاریخ به‌روزرسانی فقط وقتی متن واقعاً عوض شده (نه برای یک جمله یا فقط alt) و صاحب سایت خاموشش نکرده
        if ($aiEdits >= 3 && AgentSetting::where('site_id', $site->id)->value('refresh_show_updated_date') !== false) {
            $result = $this->withUpdatedDate($result, $refresh->before['sections'][0]);
        }

        // اسکیمای FAQ از متن نهایی (پرسش‌های تازه یا قبلی)؛ اگر همان است که الان روی سایت هست، تغییری نیست
        $faq = PostHtml::faqSchema($this->finalContent($refresh->before['sections'], $result['sections']));
        // صفحه‌ی Mixin جایی برای اسکیما ندارد
        if ($faq && $seoPlugin !== 'mixin' && $faq != json_decode((string) ($remote['faq_schema'] ?? ''), true)) {
            $result['faq_schema'] = $faq;
            $result['plan']['summary'] = trim(($result['plan']['summary'] ?? '').' '.(ContentLanguage::isPersian($this->language)
                ? 'اسکیمای پرسش‌های متداول (FAQPage) هم برای '.count($faq['mainEntity']).' سؤال این مقاله ساخته شد.'
                : 'FAQPage structured data was also built for '.count($faq['mainEntity']).' questions of this article.'));
        }

        $this->finish($refresh, $result, ($seoPlugin ? $this->cleanMeta($result['plan'], $beforeMeta) : []) + $titleMeta);
        $this->autoPublish($refresh);
    }

    /** نسخه‌ی تازه روی سایت؛ فقط اگر پست از لحظه‌ی خواندن در وردپرس تغییر نکرده باشد. */
    public function apply(ArticleRefresh $refresh): void
    {
        $before = (array) $refresh->before;
        $after = (array) $refresh->after;
        $content = $this->finalContent($before['sections'] ?? [], $after['sections'] ?? []);
        $faq = empty($after['faq_schema']) ? [] : ['faq_schema' => json_encode($after['faq_schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        $banner = ! empty($after['banner_id']) && ($banner = Banner::find($after['banner_id'])) ? ['banner' => $this->bannerPayload($banner)] : [];

        $this->push($refresh, $content, ($after['meta'] ?? []) + $faq + $banner, (string) ($before['modified'] ?? ''), ArticleRefresh::STATUS_APPLIED, ArticleRefresh::STATUS_READY);
    }

    /**
     * تصویرهای بدون alt برای همان فراخوانی AI (شماره از ۱)، با تیتر بخش و متن کنار تصویر.
     *
     * @param  array<int, array{heading:string, content:string}>  $sections
     * @return array<int, array{tag:string, file:string, section:string, near:string}>
     */
    protected function imagesWithoutAlt(array $sections): array
    {
        $images = [];

        foreach ($sections as $section) {
            foreach (PostHtml::imagesWithoutAlt($section['content']) as $image) {
                $after = substr($section['content'], strpos($section['content'], $image['tag']) + strlen($image['tag']), 600);
                $images[$image['tag']] ??= [
                    'tag' => $image['tag'],
                    'file' => $image['file'],
                    'section' => $section['heading'],
                    'near' => Str::limit(ContentAudit::plainText(mb_convert_encoding($after, 'UTF-8', 'UTF-8'), RefreshBlocks::HTML), 160),
                ];
            }
        }

        $images = array_slice(array_values($images), 0, self::MAX_ALT_IMAGES);

        return $images === [] ? [] : array_combine(range(1, count($images)), $images);
    }

    /**
     * کارهایی که بدون نوشتن متن تازه درست می‌شوند: alt تصویرها (متن از همان فراخوانی AI) و H1 اضافه‌ی داخل متن.
     *
     * @param  array<int, array{id:int, heading:string, content:string}>  $before
     * @param  array<int, array{tag:string, file:string}>  $images
     */
    protected function codeFixes(array $result, array $before, array $images): array
    {
        $persian = ContentLanguage::isPersian($this->language);
        $alts = [];

        foreach ((array) ($result['plan']['image_alts'] ?? []) as $item) {
            $image = $images[(int) ($item['image'] ?? 0)] ?? null;
            $alt = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($item['alt'] ?? ''))), " \t\"'«»");

            if ($image && mb_strlen($alt) >= 3 && mb_strlen($alt) <= 125 && ! in_array($alt, array_column($alts, 'alt'), true)) {
                $alts[$image['tag']] = ['alt' => $persian ? PersianText::normalize($alt) : $alt, 'file' => $image['file']];
            }
        }

        $sections = collect($result['sections'])->keyBy('id')->all();
        $number = (int) collect($result['sections'])->flatMap(fn (array $s) => array_column($s['edits'] ?? [], 'n'))->max();

        foreach ($before as $section) {
            foreach ($alts as $tag => $alt) {
                if (str_contains($section['content'], $tag)) {
                    $this->patchSection($sections, $section, fn (string $c) => str_replace($tag, SeoAuditFixService::setAttribute($tag, 'alt', $alt['alt']), $c), [
                        'why' => $persian ? 'متن جایگزین (alt) تصویر نوشته شد تا گوگل بفهمد تصویر چیست.' : 'Alt text was written for the image so Google understands it.',
                        'before' => $alt['file'],
                        'after' => $alt['alt'],
                    ], $number);
                }
            }

            $this->patchSection($sections, $section, fn (string $c) => PostHtml::scrollableTables($c), [
                'why' => $persian ? 'جدول داخل قاب اسکرول افقی رفت تا در موبایل از صفحه بیرون نزند.' : 'The table now scrolls sideways on phones instead of overflowing the page.',
                'before' => $persian ? 'جدول بدون اسکرول موبایل' : 'Table without mobile scroll',
                'after' => $persian ? 'جدول با اسکرول افقی در موبایل' : 'Table with sideways scroll on mobile',
            ], $number);

            if (preg_match('/<h1\b[^>]*>([\s\S]*?)<\/h1\s*>/i', $section['content'], $h1)) {
                $this->patchSection($sections, $section, fn (string $c) => PostHtml::demoteH1($c), [
                    'why' => $persian ? 'تیتر H1 داخل متن H2 شد؛ صفحه فقط یک H1 (عنوان مقاله) لازم دارد.' : 'The H1 inside the text became an H2; the page needs one H1 (the title).',
                    'before' => 'H1: '.ContentAudit::plainText($h1[1], RefreshBlocks::HTML),
                    'after' => 'H2: '.ContentAudit::plainText($h1[1], RefreshBlocks::HTML),
                ], $number);
            }
        }

        $order = array_flip(array_column($before, 'id'));
        uasort($sections, fn (array $a, array $b) => ($order[$a['id']] ?? 0) <=> ($order[$b['id']] ?? 0));
        $result['sections'] = array_values($sections);

        return $result;
    }

    /**
     * بنر سایت (مثل مقاله‌های Sevof) بعد از بخش اول پست: یکی از بنرهای ساخته‌شده‌ی سایت، وگرنه یک بنر تازه.
     * در متن فقط یک نشانه می‌رود و افزونه بنر را با لوگوی آپلودشده در سایت جایش می‌گذارد؛ پس فقط وردپرس
     * با افزونه‌ی تازه، و نه برای پستی که بنر Sevof دارد یا با صفحه‌ساز است.
     *
     * @param  array<int, array{id:int, heading:string, content:string}>  $before
     */
    protected function withBanner(array $result, Site $site, array $before): array
    {
        $connection = $this->posts->connection($site);
        $content = implode('', array_column($before, 'content'));

        if (! $connection instanceof SiteConnection
            || version_compare((string) $connection->plugin_version, PastPostsService::BANNER_MIN_VERSION, '<')
            || str_contains($content, 'sevof-banner') || str_contains($content, '<!-- sevof:be ')
            || ! ($banner = $this->siteBanner($site))) {
            return $result;
        }

        $persian = ContentLanguage::isPersian($this->language);
        $sections = collect($result['sections'])->keyBy('id')->all();
        $number = (int) collect($result['sections'])->flatMap(fn (array $s) => array_column($s['edits'] ?? [], 'n'))->max();
        $this->patchSection($sections, $before[0], fn (string $c) => rtrim($c)."\n\n".self::BANNER_MARK."\n\n", [
            'why' => $persian ? 'بنر سایت بعد از مقدمه آمد تا خواننده به محصولات و خدمات شما برسد.' : 'The site banner was added after the introduction.',
            'before' => null,
            'after' => $persian ? 'بنر '.$banner->site_name : 'Banner: '.$banner->site_name,
        ], $number);

        // پیش‌نمایش خود بنر را نشان می‌دهد؛ متن ذخیره‌شده فقط نشانه دارد
        $entry = &$sections[$before[0]['id']];
        $entry['display'] = str_replace(self::BANNER_MARK, '<div class="sevof-banner">'.$banner->html.'</div>', $entry['display'] ?? $entry['content']);
        unset($entry);

        $order = array_flip(array_column($before, 'id'));
        uasort($sections, fn (array $a, array $b) => ($order[$a['id']] ?? 0) <=> ($order[$b['id']] ?? 0));
        $result['sections'] = array_values($sections);
        $result['banner_id'] = $banner->id;

        return $result;
    }

    /** یکی از بنرهای آماده‌ی سایت (بدون هزینه)؛ اگر سایت هنوز بنری ندارد یکی ساخته می‌شود. ساخته نشد = بدون بنر. */
    protected function siteBanner(Site $site): ?Banner
    {
        $ready = fn () => Banner::where('site_id', $site->id)->where('status', Banner::STATUS_GENERATED)->whereNotNull('html')->inRandomOrder()->first();

        try {
            // همان قفل ساخت بنر مقاله‌ها، تا دو کار هم‌زمان دو بنر برای یک سایت نسازند
            return $ready() ?? Cache::lock("site-banner:{$site->id}", 150)->block(60, fn () => $ready() ?? app(BannerGeneratorService::class)->generateForSite($site, ['article_refresh_id' => $this->refreshId]));
        } catch (Throwable $e) {
            Log::warning('ai.article_refresh.banner_skipped', ['refresh_id' => $this->refreshId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** همان بسته‌ای که مقاله‌های Sevof با آن بنر می‌گیرند (لوگو هم فرستاده می‌شود تا در سایت آپلود شود). */
    protected function bannerPayload(Banner $banner): array
    {
        $logo = app(SiteLogoResolver::class)->bannerLogoWebp($banner->logo_url, (int) $banner->site_id);

        return array_filter([
            'id' => $banner->id,
            'html' => $banner->html,
            'logo_url' => $banner->logo_url,
            'site_name' => $banner->site_name,
            'logo' => $logo === null ? null : ['filename' => $logo['filename'], 'mime' => 'image/webp', 'base64' => base64_encode($logo['contents'])],
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * خط «آخرین به‌روزرسانی» اول پست (یا همان خط قبلی‌اش با تاریخ تازه)، تا خواننده و گوگل تازگی واقعی را ببینند.
     *
     * @param  array{id:int, heading:string, content:string}  $first  بخش اول پست در نسخه‌ی فعلی
     */
    protected function withUpdatedDate(array $result, array $first): array
    {
        $persian = ContentLanguage::isPersian($this->language);
        $line = '<p class="'.self::UPDATED_CLASS.'">'.($persian
            ? 'آخرین به‌روزرسانی: '.AutopilotScheduleText::toPersianDigits(ContentAudit::today()['jalali'])
            : 'Last updated: '.now()->format('F j, Y')).'</p>';
        $existing = '/<p class="'.self::UPDATED_CLASS.'">[\s\S]*?<\/p>/';

        $sections = collect($result['sections'])->keyBy('id')->all();
        $number = (int) collect($result['sections'])->flatMap(fn (array $s) => array_column($s['edits'] ?? [], 'n'))->max();
        $this->patchSection($sections, $first, fn (string $c) => preg_match($existing, $c) ? (string) preg_replace($existing, $line, $c, 1) : $line."\n\n".$c, [
            'why' => $persian ? 'تاریخ آخرین به‌روزرسانی بالای مقاله آمد تا خواننده و گوگل تازگی آن را ببینند.' : 'The last-updated date is shown at the top of the article.',
            'before' => null,
            'after' => strip_tags($line),
        ], $number);

        $order = array_flip(array_column((array) $result['sections'], 'id'));
        uasort($sections, fn (array $a, array $b) => ($a['id'] === $first['id'] ? -1 : ($b['id'] === $first['id'] ? 1 : ($order[$a['id']] ?? 0) <=> ($order[$b['id']] ?? 0))));
        $result['sections'] = array_values($sections);

        return $result;
    }

    /**
     * @param  array<int, array{id:int, content:string}>  $before  بخش‌های پست به ترتیب
     * @param  array<int, array{id:int, content:string}>  $changed  بخش‌های تغییرکرده
     */
    /**
     * پاراگراف، تیتر و آیتم لیستی که تازه نوشته شده، همان ویژگی‌ای را می‌گیرد که بیشتر همان تگ‌ها در پست دارند.
     * khorshidsan.com: قالب چپ‌چین است و نویسنده روی هر پاراگراف style="direction: rtl;" گذاشته؛ پاراگراف‌های تازه‌ی
     * ما بی‌ویژگی بودند و چپ‌چین نمایش داده می‌شدند. فقط وقتی دست‌کم ۶۰٪ همان تگ‌ها یک ویژگی مشترک دارند.
     */
    public static function matchTagAttributes(array $changed, array $before): array
    {
        $html = implode("\n", array_column($before, 'content'));
        $attributes = [];

        foreach (['p', 'h2', 'h3', 'h4', 'li'] as $tag) {
            preg_match_all('/<'.$tag.'(\s[^>]*)?>/i', $html, $m);
            $all = array_map(fn ($a) => trim((string) $a), $m[1]);
            $counts = array_count_values(array_filter($all, fn ($a) => $a !== ''));
            arsort($counts);
            $top = array_key_first($counts);

            if ($top !== null && count($all) >= 3 && $counts[$top] / count($all) >= 0.6) {
                $attributes[$tag] = $top;
            }
        }

        if ($attributes === []) {
            return $changed;
        }

        foreach ($changed as &$section) {
            if (! isset($section['content']) || ! is_string($section['content'])) {
                continue;
            }
            foreach ($attributes as $tag => $attribute) {
                $section['content'] = (string) preg_replace('/<'.$tag.'>/i', '<'.$tag.' '.$attribute.'>', $section['content']);
            }
        }
        unset($section);

        return $changed;
    }

    protected function finalContent(array $before, array $changed): string
    {
        $replacements = collect($changed)->pluck('content', 'id')->all();

        return PostHtml::join(array_map(fn (array $s) => $replacements[$s['id']] ?? $s['content'], $before));
    }

    /** نسخه‌ی قبلی دقیقاً همان‌طور که بود (متن و عنوان/توضیح گوگل) برمی‌گردد. */
    public function revert(ArticleRefresh $refresh): void
    {
        $before = (array) $refresh->before;
        $after = (array) $refresh->after;
        $meta = array_intersect_key((array) ($before['meta'] ?? []), (array) ($after['meta'] ?? []))
            + (empty($after['faq_schema']) ? [] : ['faq_schema' => (string) ($before['faq_schema'] ?? '')]);

        $this->push($refresh, (string) ($before['content'] ?? ''), $meta, (string) ($after['remote_modified'] ?? ''), ArticleRefresh::STATUS_REVERTED, ArticleRefresh::STATUS_APPLIED);
    }

    protected function push(ArticleRefresh $refresh, string $content, array $meta, string $expectedModified, string $successStatus, string $failStatus): void
    {
        $post = $refresh->wordpressArticle()->with('site')->firstOrFail();
        $connection = $this->posts->connection($post->site);

        if (! $connection || $content === '' || $expectedModified === '') {
            $refresh->update(['status' => $failStatus, 'stage' => null, 'error' => 'WordPress is not connected or this update is incomplete.']);

            return;
        }

        $this->setStage($refresh, self::STAGE_PUBLISHING);
        $result = $this->posts->update($connection, (int) $post->wp_post_id, ['content' => $content, 'expected_modified' => $expectedModified] + $meta);

        if (! ($result['ok'] ?? false)) {
            $conflict = ($result['status_code'] ?? 0) === 409;
            $refresh->update([
                'status' => $failStatus,
                'stage' => null,
                'error' => $conflict
                    ? 'This article was edited on the site after the proposal was made. Nothing was changed, so your edits are kept.'
                    : 'Publishing to the site failed: '.Str::limit((string) ($result['message'] ?? 'Unknown error'), 400),
            ]);

            return;
        }

        $modified = (string) ($result['body']['modified'] ?? '');
        $refresh->update([
            'status' => $successStatus,
            'stage' => null,
            'error' => null,
            'after' => array_merge((array) $refresh->after, ['remote_modified' => $modified]),
            'applied_at' => $successStatus === ArticleRefresh::STATUS_APPLIED ? now() : $refresh->applied_at,
        ]);
        $post->update(['modified_at' => now()] + (isset($meta['title']) ? ['title' => $meta['title']] : []));
    }
}
