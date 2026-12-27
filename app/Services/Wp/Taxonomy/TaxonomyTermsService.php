<?php

namespace App\Services\Wp\Taxonomy;

use App\Exceptions\SiteUnreachableException;
use App\Models\Site;
use App\Models\SiteConnection;
use App\Models\SiteTaxonomyTerm;
use App\Models\ShopifyConnection;
use App\Services\Shopify\ShopifyCollectionTerms;
use App\Services\Wp\ArticlePublishService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Reads and writes a site's categories / brands / tags.
 *
 * Shopify stores (resolved first, like the publisher resolvers) use their collections through
 * ShopifyCollectionTerms. WordPress sites go through the Sevof Connector plugin (1.1.0+):
 *   GET  sevof-connector/v1/taxonomies                 → taxonomies present on the site
 *   GET  sevof-connector/v1/taxonomies/terms           → terms of one taxonomy (paginated, with current SEO)
 *   PUT  sevof-connector/v1/taxonomies/terms/{term_id} → write a term's text and SEO
 */
class TaxonomyTermsService
{
    public const MIN_PLUGIN_VERSION = '1.1.0';

    protected const PATH = '/index.php?rest_route=/sevof-connector/v1/taxonomies';

    protected const SIGNING_PATH = 'sevof-connector/v1/taxonomies';

    protected const PER_PAGE = 100;

    /** Page ceiling per taxonomy (100 × 20 = 2,000 terms). */
    protected const MAX_PAGES = 20;

    public function __construct(
        protected ArticlePublishService $publisher,
        protected ShopifyCollectionTerms $collections,
    ) {}

    /** The connected Shopify store of this site, if any (Shopify wins, as in the publisher resolvers). */
    public function shopify(Site $site): ?ShopifyConnection
    {
        $connection = $site->shopifyConnection;

        return $connection?->isConnected() ? $connection : null;
    }

    /** null means the site can use category SEO; otherwise the reason shown to the user. */
    public function unavailableReason(Site $site): ?string
    {
        if ($shopify = $this->shopify($site)) {
            return $shopify->can('write_products') ? null : ShopifyConnection::BLOG_ONLY_MESSAGE;
        }

        $connection = $site->connection;

        if (! $connection || ! $connection->isConnected()) {
            return 'This site is not connected yet. Connect your Shopify store, or install the Sevof Connector plugin on WordPress, from the Automation section.';
        }

        if (version_compare((string) $connection->plugin_version, self::MIN_PLUGIN_VERSION, '<')) {
            return 'The Sevof Connector plugin on the site is outdated; category SEO needs version '.self::MIN_PLUGIN_VERSION.' or later.';
        }

        return null;
    }

    /**
     * The site's taxonomies: [['taxonomy' => 'product_cat', 'label' => '...', 'count' => 12], ...],
     * only those known in SiteTaxonomyTerm::LABELS.
     *
     * @return list<array{taxonomy:string,label:string,count:int}>
     */
    public function taxonomies(Site $site): array
    {
        if ($shopify = $this->shopify($site)) {
            return $this->collections->taxonomies($shopify);
        }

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
     * Syncs every term of the site (each known taxonomy) and removes terms that are gone from the site.
     *
     * @return array{taxonomies:int, terms:int}
     */
    public function sync(Site $site): array
    {
        $syncedAt = now();
        $terms = 0;

        if ($shopify = $this->shopify($site)) {
            $taxonomies = [['taxonomy' => ShopifyCollectionTerms::TAXONOMY]];
            $terms = $this->collections->sync($site, $shopify, $syncedAt);
        } else {
            $taxonomies = $this->taxonomies($site);

            foreach ($taxonomies as $taxonomy) {
                $terms += $this->syncTaxonomy($site, $taxonomy['taxonomy'], $syncedAt);
            }
        }

        // A term not seen in this run was deleted or made private on the site (or the site changed platform)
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

    /** Writes a term's text and SEO through the plugin; returns the raw call() result so the status code is visible. */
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

    /** Signed request to the plugin (the query string is not part of the signed path, hence $signingPath). */
    protected function request(?SiteConnection $connection, string $method, string $path, string $signingPath, array $payload = []): array
    {
        if (! $connection) {
            throw new RuntimeException('This site is not connected to WordPress.');
        }

        $result = $this->publisher->signedRequest($connection, $method, $path, $payload, $signingPath);

        if ($result['ok'] ?? false) {
            if (! is_array($result['body'] ?? null)) {
                Log::warning('taxonomy_terms.non_json_response', ['url' => $connection->wp_url.$path, 'status' => $result['status_code'] ?? null]);

                throw new RuntimeException('The site returned an HTML page instead of the plugin response; a cache plugin or firewall is probably caching or blocking the rest_route path.');
            }

            return $result['body'];
        }

        if (($result['status_code'] ?? 0) === 404 && ($result['body']['code'] ?? '') === 'rest_no_route') {
            throw new RuntimeException('The Sevof Connector plugin on the site does not support this; update it to version '.self::MIN_PLUGIN_VERSION.' or later.');
        }

        throw new (SiteUnreachableException::matches($result) ? SiteUnreachableException::class : RuntimeException::class)(
            'Could not reach the site: '.Str::limit((string) ($result['message'] ?? 'unknown error'), 300)
        );
    }
}
