<?php

namespace App\Services\SeoAudit;

use App\Models\SeoAuditIssue;
use App\Models\SeoAuditPage;
use App\Models\WordpressArticle;
use App\Services\Shopify\ShopifySeoService;
use App\Services\Wp\PastPostsService;
use App\Services\Wp\SiteSeoService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * پاک‌سازی عنوان/توضیح‌هایی که سئو دکتر با مثالِ خودِ پرامپت نوشت.
 * پرامپت تا ۱۴۰۵/۰۹/۲۰ می‌گفت «مدل، سایز یا کدی که در نام صفحه هست (مثل PC220-7 یا ۶۰ تن) را نگه دار» و مدل همان مثال را
 * به صدها عنوان و توضیح چسباند («تعمیر جارو برقی ۶۰ تن»، «سنگ راف رزکوارتز ۶۰ تن»).
 *
 * فقط وقتی تغییر می‌دهد که: آن عبارت در خود صفحه نیست (محصولی که واقعاً ۶۰ تنی است دست نمی‌خورد) و مقدار فعلی روی سایت
 * هنوز عیناً همانی است که یوتیکس نوشته (اگر صاحب سایت خودش عوضش کرده، دست نمی‌خورد). نسخه‌ی اصلیِ قبل از یوتیکس
 * (fix.before) دست نمی‌خورد تا «برگرداندن» همچنان کار کند.
 */
class SeoExampleLeakCleaner
{
    /** مثال‌های پرامپت قدیمی، با «۶۰ تنی» و شکل‌های عددی لاتین */
    public const LEAK = '/[\s\x{200c}]*(?:\(?PC220-7\)?|(?:[0-9۰-۹]+[\s\x{200c}]*تا[\s\x{200c}]*)?(?:۶۰|60)[\s\x{200c}]*تن(?:ی)?(?![\p{L}]))/u';

    /** سایتی که مثال‌های پرامپت از محصولاتش برداشته شده بود: «PC220-7» و «۶۰ تن» آنجا واقعی است */
    public const SOURCE_SITES = ['shahabkmatsu.ir'];

    public function __construct(
        protected ShopifySeoService $shopify,
        protected SiteSeoService $siteSeo,
        protected PastPostsService $posts,
    ) {}

    public static function clean(string $value): string
    {
        $value = (string) preg_replace(self::LEAK, '', $value);
        $value = (string) preg_replace('/\s+([،,.!؟?:|])/u', '$1', $value);
        $value = (string) preg_replace('/\|\s*\|/u', '|', $value);
        // عنوان با جداکننده‌ی « | » نوشته می‌شود؛ بعد از حذف فاصله‌ی قبل از | دوباره گذاشته می‌شود
        $value = (string) preg_replace('/\s*\|\s*/u', ' | ', $value);

        // جداکننده‌ای که بعد از حذف، اول یا آخر متن مانده («محصولات تابلویی متنوع |»)
        $value = (string) preg_replace('/^[\s|،,:\-–—]+|[\s|،,:\-–—]+$/u', '', $value);

        return trim((string) preg_replace('/\s{2,}/u', ' ', $value));
    }

    /** @return Collection<int, array> یک ردیف برای هر تغییر: وضعیت و متن قبل/بعد */
    public function run(bool $apply, ?int $siteId = null, ?int $limit = null): Collection
    {
        $issues = SeoAuditIssue::with(['audit.site', 'page'])
            ->where('fix_status', SeoAuditIssue::FIX_APPLIED)
            ->whereNotNull('fix')
            ->where(fn ($q) => $q->where('fix', 'like', '%۶۰ تن%')->orWhere('fix', 'like', '%60 تن%')->orWhere('fix', 'like', '%PC220-7%'))
            ->when($siteId, fn ($q) => $q->whereHas('audit', fn ($a) => $a->where('site_id', $siteId)))
            ->orderBy('id')
            ->when($limit, fn ($q) => $q->limit($limit))
            ->get();

        return $issues->map(fn (SeoAuditIssue $issue) => $this->one($issue, $apply))->filter()->values();
    }

    protected function one(SeoAuditIssue $issue, bool $apply): ?array
    {
        $fix = (array) $issue->fix;
        $type = (string) ($fix['type'] ?? '');
        $value = trim((string) ($fix['proposal']['value'] ?? ''));

        if (! in_array($type, ['meta_title', 'meta_description'], true) || $value === '' || ! preg_match(self::LEAK, $value)) {
            return null;
        }

        $site = $issue->audit->site;
        if (in_array($site?->domain, self::SOURCE_SITES, true)) {
            return null;
        }
        $row = ['issue_id' => $issue->id, 'site' => $site?->domain, 'via' => $fix['via'] ?? null, 'field' => $type, 'url' => rawurldecode((string) ($issue->page->url ?? $fix['url'] ?? '')), 'from' => $value, 'to' => self::clean($value)];

        // صفحه‌ای که خودش «۶۰ تن» دارد (مثلاً جرثقیل ۶۰ تنی) نشت نیست. فقط آدرس، H1 و تیترها:
        // عنوان اسکن‌شده و fix.before در اسکن دوم همان متن نشت‌کرده‌ی اسکن اول‌اند
        $data = (array) ($issue->page->data ?? []);
        $source = implode(' ', [rawurldecode((string) ($issue->page->url ?? '')), json_encode($data['h1'] ?? [], JSON_UNESCAPED_UNICODE), json_encode(array_column((array) ($data['headings'] ?? []), 'text'), JSON_UNESCAPED_UNICODE)]);
        if (preg_match(self::LEAK, $source)) {
            return $row + ['status' => 'genuine'];
        }
        if ($row['to'] === '' || mb_strlen($row['to']) < 10) {
            return $row + ['status' => 'too_short'];
        }
        if (! $apply) {
            return $row + ['status' => 'would_fix'];
        }

        try {
            $live = $this->live($issue, $fix, $type);
            if ($live === null) {
                return $row + ['status' => 'no_connection'];
            }
            if (trim($live) !== $value) {
                return $row + ['status' => 'changed_on_site', 'live' => $live];
            }
            $this->write($issue, $fix, $type, $row['to']);
        } catch (Throwable $e) {
            return $row + ['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 200)];
        }

        $fix['proposal']['value'] = $row['to'];
        $fix['leak_cleaned'] = ['from' => $value, 'at' => now()->toIso8601String()];
        $issue->update(['fix' => $fix]);

        return $row + ['status' => 'fixed'];
    }

    /**
     * دور دوم، از روی خود سایت: هر صفحه‌ای که سئو دکتر رویش نشت داشت (هر اسکنی، حتی ردیف‌هایی که JSON آن‌ها ۶
     * ذخیره شده و LIKE پیدایشان نمی‌کند)، عنوان و توضیح فعلی‌اش خوانده می‌شود و اگر هنوز «۶۰ تن» دارد پاک می‌شود.
     * لازم است چون اسکن بعدی گاهی همان صفحه را دوباره با نشت نوشته و ردیف قدیمی دیگر با سایت یکی نیست.
     *
     * @return Collection<int, array>
     */
    public function sweepLive(bool $apply, ?int $siteId = null, int $pauseMs = 0): Collection
    {
        $leak = fn ($q) => $q->where('fix', 'like', '%۶۰ تن%')->orWhere('fix', 'like', '%60 تن%')->orWhere('fix', 'like', '%PC220-7%')
            ->orWhere('fix', 'like', '%\\\\u06f6\\\\u06f0 \\\\u062a\\\\u0646%');

        return SeoAuditIssue::with(['audit.site', 'page'])
            ->whereIn('fix_status', [SeoAuditIssue::FIX_APPLIED, SeoAuditIssue::FIX_REVERTED])
            ->where($leak)
            ->when($siteId, fn ($q) => $q->whereHas('audit', fn ($a) => $a->where('site_id', $siteId)))
            ->orderByDesc('id')
            ->get()
            ->filter(fn (SeoAuditIssue $i) => in_array($i->fix['type'] ?? null, ['meta_title', 'meta_description'], true) && ! in_array($i->audit->site?->domain, self::SOURCE_SITES, true))
            // هر صفحه و هر فیلد یک بار، با تازه‌ترین تغییر
            ->unique(fn (SeoAuditIssue $i) => $i->audit->site_id.'|'.($i->fix['via'] ?? '').'|'.json_encode($i->fix['target'] ?? $i->fix['url'] ?? $i->fix['post_id'] ?? null).'|'.$i->fix['type'])
            ->map(function (SeoAuditIssue $issue) use ($apply, $pauseMs) {
                $fix = (array) $issue->fix;
                $type = (string) $fix['type'];
                $row = ['issue_id' => $issue->id, 'site' => $issue->audit->site?->domain, 'via' => $fix['via'] ?? null, 'field' => $type, 'url' => rawurldecode((string) ($issue->page->url ?? $fix['url'] ?? ''))];
                $data = (array) ($issue->page->data ?? []);
                $source = implode(' ', [$row['url'], json_encode($data['h1'] ?? [], JSON_UNESCAPED_UNICODE), json_encode(array_column((array) ($data['headings'] ?? []), 'text'), JSON_UNESCAPED_UNICODE)]);

                try {
                    $live = $this->live($issue, $fix, $type);
                    if ($live === null) {
                        return $row + ['status' => 'no_connection'];
                    }
                    if (! preg_match(self::LEAK, $live)) {
                        return $row + ['status' => 'clean'];
                    }
                    if (preg_match(self::LEAK, $source)) {
                        return $row + ['status' => 'genuine', 'live' => $live];
                    }
                    $to = self::clean($live);
                    if (! $apply || mb_strlen($to) < 10) {
                        return $row + ['status' => $apply ? 'too_short' : 'would_fix', 'from' => $live, 'to' => $to];
                    }
                    $this->write($issue, $fix, $type, $to);
                    usleep($pauseMs * 1000);
                } catch (Throwable $e) {
                    return $row + ['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 200)];
                }

                return $row + ['status' => 'fixed', 'from' => $live, 'to' => $to];
            })
            ->values();
    }

    /**
     * دور سوم، از روی آخرین اسکن هر سایت: سئو دکتر فقط ۵ اسکن آخر را نگه می‌دارد و ردیف تغییرهای اسکن‌های پاک‌شده
     * هم پاک شده‌اند، ولی عنوانی که نوشته بودند هنوز روی سایت است (tamiriran.com: ۱۲۰ صفحه «… ۶۰ تن | تعمیر ایران»).
     * هر صفحه‌ی آخرین اسکن که عنوان یا توضیحش نشت دارد، مستقیم روی سایت خوانده و پاک می‌شود.
     *
     * @return Collection<int, array>
     */
    public function sweepPages(bool $apply, ?int $siteId = null, int $pauseMs = 0): Collection
    {
        $latest = DB::table('seo_audits')->where('status', 'done')->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->selectRaw('site_id, max(id) id')->groupBy('site_id')->pluck('id', 'site_id');

        $pages = SeoAuditPage::whereIn('seo_audit_id', $latest->values())
            ->where(fn ($q) => $q->where('title', 'like', '%۶۰ تن%')->orWhere('title', 'like', '%60 تن%')->orWhere('title', 'like', '%PC220-7%')
                ->orWhere('data', 'like', '%۶۰ تن%')->orWhere('data', 'like', '%\\\\u06f6\\\\u06f0 \\\\u062a\\\\u0646%'))
            ->with('audit.site')
            ->get();

        $out = collect();
        foreach ($pages as $page) {
            $site = $page->audit->site;
            if (in_array($site?->domain, self::SOURCE_SITES, true)) {
                continue;
            }
            $url = (string) ($page->final_url ?: $page->url);
            $data = (array) $page->data;
            $row = ['page_id' => $page->id, 'site' => $site?->domain, 'url' => rawurldecode($url)];
            $source = implode(' ', [rawurldecode($url), json_encode($data['h1'] ?? [], JSON_UNESCAPED_UNICODE), json_encode(array_column((array) ($data['headings'] ?? []), 'text'), JSON_UNESCAPED_UNICODE)]);

            if (preg_match(self::LEAK, $source)) {
                $out->push($row + ['status' => 'genuine']);

                continue;
            }

            // سایت‌هایی مثل tamiriran.com بیش از چند درخواست در دقیقه را با 429 رد می‌کنند
            usleep($pauseMs * 1000);

            try {
                $shopifyConnection = $site ? $this->shopify->connection($site) : null;
                $target = $shopifyConnection ? ShopifySeoService::target($url) : null;
                $wp = ! $shopifyConnection && $site ? $this->siteSeo->connection($site) : null;

                if ($target) {
                    $entity = $this->shopify->read($shopifyConnection, $target);
                    $live = ['seo_title' => (string) $entity['seo_title'], 'seo_description' => (string) $entity['seo_description']];
                } elseif ($wp) {
                    $meta = $this->siteSeo->meta($wp, $url);
                    $live = ['meta_title' => (string) ($meta['meta_title'] ?? ''), 'meta_description' => (string) ($meta['meta_description'] ?? '')];
                } else {
                    $out->push($row + ['status' => 'no_connection']);

                    continue;
                }

                $changes = array_map(fn ($v) => self::clean($v), array_filter($live, fn ($v) => $v !== '' && preg_match(self::LEAK, $v)));
                $changes = array_filter($changes, fn ($v) => mb_strlen($v) >= 10);
                if ($changes === []) {
                    $out->push($row + ['status' => 'clean']);

                    continue;
                }
                if ($apply) {
                    usleep($pauseMs * 1000);
                    $target ? $this->shopify->update($shopifyConnection, $target, $changes) : $this->siteSeo->putMeta($wp, $url, $changes);
                }
                $out->push($row + ['status' => $apply ? 'fixed' : 'would_fix', 'from' => array_intersect_key($live, $changes), 'to' => $changes]);
            } catch (Throwable $e) {
                $out->push($row + ['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return $out;
    }

    /** مقدار فعلی همان فیلد روی سایت؛ null یعنی اتصال نیست. */
    protected function live(SeoAuditIssue $issue, array $fix, string $type): ?string
    {
        $site = $issue->audit->site;
        $via = $fix['via'] ?? 'wp_post';

        if ($via === 'shopify') {
            $connection = $this->shopify->connection($site);

            return $connection ? (string) ($this->shopify->read($connection, (array) $fix['target'])[$type === 'meta_title' ? 'seo_title' : 'seo_description'] ?? '') : null;
        }
        if ($via === 'site_meta') {
            $connection = $this->siteSeo->connection($site);

            return $connection ? (string) ($this->siteSeo->meta($connection, (string) $fix['url'])[$type] ?? '') : null;
        }

        $connection = $this->posts->connection($site);
        $post = WordpressArticle::find($fix['post_id'] ?? 0);

        return $connection && $post ? (string) ($this->posts->fetch($connection, (int) $post->wp_post_id)['seo'][$type] ?? '') : null;
    }

    protected function write(SeoAuditIssue $issue, array $fix, string $type, string $value): void
    {
        $site = $issue->audit->site;
        $via = $fix['via'] ?? 'wp_post';

        if ($via === 'shopify') {
            $this->shopify->update($this->shopify->connection($site), (array) $fix['target'], [$type === 'meta_title' ? 'seo_title' : 'seo_description' => $value]);

            return;
        }
        if ($via === 'site_meta') {
            $this->siteSeo->putMeta($this->siteSeo->connection($site), (string) $fix['url'], [$type => $value]);

            return;
        }

        $connection = $this->posts->connection($site);
        $post = WordpressArticle::findOrFail($fix['post_id'] ?? 0);
        $remote = $this->posts->fetch($connection, (int) $post->wp_post_id);
        $result = $this->posts->update($connection, (int) $post->wp_post_id, ['content' => (string) ($remote['content'] ?? ''), 'expected_modified' => (string) ($remote['modified'] ?? ''), $type => $value]);
        if (! ($result['ok'] ?? false)) {
            throw new \RuntimeException((string) ($result['message'] ?? 'ذخیره روی سایت ناموفق بود.'));
        }
    }
}
