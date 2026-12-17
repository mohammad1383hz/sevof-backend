<?php

namespace App\Services\Wp\Taxonomy;

use App\Exceptions\SiteUnreachableException;
use App\Models\Site;
use App\Models\SiteConnection;
use App\Models\SiteTaxonomyTerm;
use App\Services\Wp\ArticlePublishService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * خواندن و نوشتن دسته‌بندی/برند/برچسب سایت از طریق افزونه‌ی یوتیکس.
 *
 * سمت پلاگین (۱.۱۶.۰ به بالا):
 *   GET  sevof-connector/v1/taxonomies                 → فهرست taxonomyهای موجود سایت
 *   GET  sevof-connector/v1/taxonomies/terms           → ترم‌های یک taxonomy (صفحه‌بندی‌شده، با سئوی فعلی)
 *   PUT  sevof-connector/v1/taxonomies/terms/{term_id} → نوشتن توضیحات و سئوی ترم
 */
class TaxonomyTermsService
{
    public const MIN_PLUGIN_VERSION = '1.16.0';

    protected const PATH = '/index.php?rest_route=/sevof-connector/v1/taxonomies';

    protected const SIGNING_PATH = 'sevof-connector/v1/taxonomies';

    protected const PER_PAGE = 100;

    /** سقف صفحه برای هر taxonomy (۱۰۰ × ۲۰ = ۲۰۰۰ ترم). */
    protected const MAX_PAGES = 20;

    public function __construct(protected ArticlePublishService $publisher) {}

    /** null یعنی این سایت فعلاً نمی‌تواند از این بخش استفاده کند (پیام فارسی برای کاربر). */
    public function unavailableReason(Site $site): ?string
    {
        $connection = $site->connection;

        if (! $connection || ! $connection->isConnected()) {
            return 'این سایت هنوز به وردپرس متصل نشده است. ابتدا از بخش «اتوماسیون» افزونه‌ی یوتیکس را نصب و سایت را متصل کنید.';
        }

        if (version_compare((string) $connection->plugin_version, self::MIN_PLUGIN_VERSION, '<')) {
            return 'افزونه‌ی یوتیکس روی سایت قدیمی است؛ برای سئوی دسته‌بندی‌ها نسخه‌ی '.self::MIN_PLUGIN_VERSION.' یا بالاتر را نصب کنید.';
        }

        return null;
    }

    /**
     * taxonomyهای سایت: [['taxonomy' => 'product_cat', 'label' => '...', 'count' => 12], ...]
     * فقط آن‌هایی که در SiteTaxonomyTerm::LABELS شناخته شده‌اند.
     *
     * @return list<array{taxonomy:string,label:string,count:int}>
     */
    public function taxonomies(Site $site): array
    {
        $body = $this->request($site->connection, 'GET', self::PATH, self::SIGNING_PATH);
        $out = [];

        foreach ((array) ($body['items'] ?? []) as $item) {
            $taxonomy = (string) ($item['taxonomy'] ?? '');

            if ($taxonomy === '' || ! isset(SiteTaxonomyTerm::LABELS[$taxonomy])) {
                continue;
            }

            $out[] = [
                'taxonomy' => $taxonomy,
                'label' => SiteTaxonomyTerm::LABELS[$taxonomy],
                'count' => (int) ($item['count'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * همگام‌سازی همه‌ی ترم‌های سایت (برای هر taxonomy شناخته‌شده) و حذف ترم‌هایی که دیگر روی سایت نیستند.
     *
     * @return array{taxonomies:int, terms:int}
     */
    public function sync(Site $site): array
    {
        $taxonomies = $this->taxonomies($site);
        $syncedAt = now();
        $terms = 0;

        foreach ($taxonomies as $taxonomy) {
            $terms += $this->syncTaxonomy($site, $taxonomy['taxonomy'], $syncedAt);
        }

        // ترمی که در این اجرا دیده نشد، روی سایت پاک یا خصوصی شده است
        if ($terms > 0) {
            SiteTaxonomyTerm::where('site_id', $site->id)
                ->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '<', $syncedAt))
                ->whereDoesntHave('optimizations')
                ->delete();
        }

        return ['taxonomies' => count($taxonomies), 'terms' => $terms];
    }

    protected function syncTaxonomy(Site $site, string $taxonomy, \DateTimeInterface $syncedAt): int
    {
        $page = 1;
        $count = 0;

        do {
            $body = $this->request(
                $site->connection,
                'GET',
                self::PATH.'/terms&taxonomy='.rawurlencode($taxonomy).'&page='.$page.'&per_page='.self::PER_PAGE,
                self::SIGNING_PATH.'/terms',
            );

            $items = (array) ($body['items'] ?? []);
            $rows = [];

            foreach ($items as $item) {
                if (! isset($item['id'], $item['name'])) {
                    continue;
                }

                $rows[] = [
                    'site_id' => $site->id,
                    'taxonomy' => $taxonomy,
                    'external_id' => (int) $item['id'],
                    'parent_external_id' => ((int) ($item['parent'] ?? 0)) ?: null,
                    'name' => Str::limit((string) $item['name'], 250, ''),
                    'slug' => Str::limit((string) ($item['slug'] ?? ''), 180, ''),
                    'url' => Str::limit((string) ($item['permalink'] ?? ''), 490, '') ?: null,
                    'items_count' => (int) ($item['count'] ?? 0),
                    'description' => (string) ($item['description'] ?? ''),
                    'meta_title' => Str::limit((string) ($item['seo']['meta_title'] ?? ''), 490, '') ?: null,
                    'meta_description' => Str::limit((string) ($item['seo']['meta_description'] ?? ''), 990, '') ?: null,
                    'focus_keyword' => Str::limit((string) ($item['seo']['focus_keyword'] ?? ''), 180, '') ?: null,
                    'synced_at' => $syncedAt,
                    'created_at' => $syncedAt,
                    'updated_at' => $syncedAt,
                ];
            }

            if ($rows !== []) {
                SiteTaxonomyTerm::upsert(
                    $rows,
                    ['site_id', 'taxonomy', 'external_id'],
                    ['parent_external_id', 'name', 'slug', 'url', 'items_count', 'description', 'meta_title', 'meta_description', 'focus_keyword', 'synced_at', 'updated_at'],
                );
                $count += count($rows);
            }

            $page++;
        } while (count($items) >= self::PER_PAGE && $page <= self::MAX_PAGES);

        return $count;
    }

    /** نوشتن متن و سئوی یک ترم روی سایت؛ خروجی خام call() تا کد وضعیت هم دیده شود. */
    public function update(SiteConnection $connection, int $termId, array $payload): array
    {
        return $this->publisher->signedRequest(
            $connection,
            'PUT',
            self::PATH.'/terms/'.$termId,
            $payload,
            self::SIGNING_PATH.'/terms/'.$termId,
        );
    }

    /** درخواست امضاشده به افزونه (کوئری‌استرینگ در مسیر امضا نمی‌آید، پس $signingPath جداست). */
    protected function request(?SiteConnection $connection, string $method, string $path, string $signingPath, array $payload = []): array
    {
        if (! $connection) {
            throw new RuntimeException('این سایت به وردپرس متصل نیست.');
        }

        $result = $this->publisher->signedRequest($connection, $method, $path, $payload, $signingPath);

        if ($result['ok'] ?? false) {
            if (! is_array($result['body'] ?? null)) {
                Log::warning('taxonomy_terms.non_json_response', ['url' => $connection->wp_url.$path, 'status' => $result['status_code'] ?? null]);

                throw new RuntimeException('سایت به‌جای پاسخ افزونه یک صفحه‌ی HTML برگرداند؛ احتمالاً افزونه‌ی کش یا فایروال مسیر rest_route را کش یا مسدود کرده است.');
            }

            return $result['body'];
        }

        if (($result['status_code'] ?? 0) === 404 && ($result['body']['code'] ?? '') === 'rest_no_route') {
            throw new RuntimeException('افزونه‌ی یوتیکس روی سایت این قابلیت را ندارد؛ آن را به نسخه‌ی '.self::MIN_PLUGIN_VERSION.' یا بالاتر به‌روز کنید.');
        }

        throw new (SiteUnreachableException::matches($result) ? SiteUnreachableException::class : RuntimeException::class)(
            'ارتباط با سایت ناموفق بود: '.Str::limit((string) ($result['message'] ?? 'خطای نامشخص'), 300)
        );
    }
}
