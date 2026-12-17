<?php

namespace App\Services\Shopify;

use App\Models\ShopifyConnection;
use App\Models\Site;
use App\Models\SiteTaxonomyTerm;
use App\Services\Products\PageProduct\ProductContentSanitizer;
use Illuminate\Support\Str;

/**
 * Category SEO on Shopify: collections are the store's categories.
 *
 * - sync() mirrors every collection into site_taxonomy_terms (taxonomy = "shopify_collection",
 *   external_id = the numeric legacyResourceId, so the GID is "gid://shopify/Collection/{external_id}").
 * - publish() writes the approved fields with collectionUpdate. Shopify collections have one body
 *   (descriptionHtml) and seo{title,description}; the intro and the FAQ are kept inside that body as
 *   marked blocks, so a later publish replaces them instead of adding a second copy. Shopify has no
 *   focus keyword, so that field is reported as skipped.
 */
class ShopifyCollectionTerms
{
    public const TAXONOMY = 'shopify_collection';

    public const INTRO_START = '<!--sevof-intro-->';

    public const INTRO_END = '<!--/sevof-intro-->';

    protected const PAGE_SIZE = 100;

    /** 100 × 20 = 2,000 collections, the same ceiling as WordPress terms. */
    protected const MAX_PAGES = 20;

    protected const FIELDS = 'id legacyResourceId title handle descriptionHtml seo { title description } productsCount { count }';

    /** @return list<array{taxonomy:string,label:string,count:int}> */
    public function taxonomies(ShopifyConnection $connection): array
    {
        $count = (int) data_get($this->client($connection)->query('{ collectionsCount { count } }'), 'collectionsCount.count', 0);

        return [[
            'taxonomy' => self::TAXONOMY,
            'label' => SiteTaxonomyTerm::LABELS[self::TAXONOMY],
            'count' => $count,
        ]];
    }

    /** Upserts every collection of the store; returns how many were seen. */
    public function sync(Site $site, ShopifyConnection $connection, \DateTimeInterface $syncedAt): int
    {
        $client = $this->client($connection);
        $storefront = $connection->storefrontUrl();
        $after = null;
        $page = 0;
        $count = 0;

        do {
            $result = (array) ($client->query('query($first: Int!, $after: String) {
                collections(first: $first, after: $after, sortKey: TITLE) {
                    nodes { '.self::FIELDS.' }
                    pageInfo { hasNextPage endCursor }
                }
            }', ['first' => self::PAGE_SIZE, 'after' => $after])['collections'] ?? []);

            $rows = [];

            foreach ((array) ($result['nodes'] ?? []) as $node) {
                $id = (int) ($node['legacyResourceId'] ?? 0);
                $handle = (string) ($node['handle'] ?? '');

                if ($id <= 0 || $handle === '') {
                    continue;
                }

                $rows[] = [
                    'site_id' => $site->id,
                    'taxonomy' => self::TAXONOMY,
                    'external_id' => $id,
                    'parent_external_id' => null,
                    'name' => Str::limit((string) ($node['title'] ?? $handle), 250, ''),
                    'slug' => Str::limit($handle, 180, ''),
                    'url' => Str::limit($storefront.'/collections/'.$handle, 490, ''),
                    'items_count' => (int) data_get($node, 'productsCount.count', 0),
                    'description' => (string) ($node['descriptionHtml'] ?? ''),
                    'meta_title' => Str::limit((string) data_get($node, 'seo.title', ''), 490, '') ?: null,
                    'meta_description' => Str::limit((string) data_get($node, 'seo.description', ''), 990, '') ?: null,
                    'focus_keyword' => null,
                    'synced_at' => $syncedAt,
                    'created_at' => $syncedAt,
                    'updated_at' => $syncedAt,
                ];
            }

            if ($rows !== []) {
                SiteTaxonomyTerm::upsert(
                    $rows,
                    ['site_id', 'taxonomy', 'external_id'],
                    ['name', 'slug', 'url', 'items_count', 'description', 'meta_title', 'meta_description', 'synced_at', 'updated_at'],
                );
                $count += count($rows);
            }

            $after = data_get($result, 'pageInfo.endCursor');
            $page++;
        } while (data_get($result, 'pageInfo.hasNextPage') && $after && $page < self::MAX_PAGES);

        return $count;
    }

    /**
     * Writes the payload built by CategorySeoPublishService (intro, description, faq, meta_title,
     * meta_description, focus_keyword) to the collection. Returns the same shape as the WordPress
     * plugin response so the caller handles both platforms alike.
     *
     * @return array{ok:bool, status_code:int, body:array{updated_fields:list<string>, description:string, seo_warning:?string}}
     */
    public function publish(ShopifyConnection $connection, SiteTaxonomyTerm $term, array $payload, string $language): array
    {
        $client = $this->client($connection);
        $gid = 'gid://shopify/Collection/'.(int) $term->external_id;

        $node = $client->query('query($id: ID!) { collection(id: $id) { '.self::FIELDS.' } }', ['id' => $gid])['collection'] ?? null;

        if (! is_array($node)) {
            throw new ShopifyApiException('This collection was not found in the Shopify store.', 404);
        }

        $updated = [];
        $input = ['id' => $gid];
        $touchesBody = isset($payload['intro']) || isset($payload['description']) || isset($payload['faq']);

        if ($touchesBody) {
            $current = (string) ($node['descriptionHtml'] ?? '');
            $html = $this->composeBody($current, $payload, $language);

            if ($html !== $current) {
                $input['descriptionHtml'] = $html;
            }

            foreach (['intro', 'description', 'faq'] as $key) {
                if (isset($payload[$key])) {
                    $updated[] = $key;
                }
            }
        }

        if (isset($payload['meta_title']) || isset($payload['meta_description'])) {
            $input['seo'] = [
                'title' => (string) ($payload['meta_title'] ?? data_get($node, 'seo.title', '')),
                'description' => (string) ($payload['meta_description'] ?? data_get($node, 'seo.description', '')),
            ];

            foreach (['meta_title', 'meta_description'] as $key) {
                if (isset($payload[$key])) {
                    $updated[] = $key;
                }
            }
        }

        if (count($input) > 1) {
            $client->mutate('collectionUpdate', 'mutation($input: CollectionInput!) {
                collectionUpdate(input: $input) { collection { id } userErrors { field message } }
            }', ['input' => $input]);
        }

        return [
            'ok' => true,
            'status_code' => 200,
            'body' => [
                'updated_fields' => $updated,
                'replaced_existing' => isset($payload['description']),
                'description' => (string) ($input['descriptionHtml'] ?? $node['descriptionHtml'] ?? ''),
                'seo_plugin' => 'shopify',
                'seo_warning' => isset($payload['focus_keyword'])
                    ? 'Shopify has no focus keyword field, so the focus keyword was not saved; it is still used in the title, meta description and text.'
                    : null,
            ],
        ];
    }

    /**
     * intro block + the store's own text (or the new SEO text) + FAQ block. Blocks Sevof wrote earlier are
     * replaced; text the merchant wrote is kept unless a new description was approved.
     */
    public function composeBody(string $current, array $payload, string $language): string
    {
        $introPattern = '/'.preg_quote(self::INTRO_START, '/').'.*?'.preg_quote(self::INTRO_END, '/').'/su';
        $oldIntro = preg_match($introPattern, $current, $m) ? $m[0] : '';
        $faqPattern = '/'.preg_quote(ProductContentSanitizer::FAQ_START, '/').'.*?'.preg_quote(ProductContentSanitizer::FAQ_END, '/').'/su';
        $oldFaq = preg_match($faqPattern, $current, $f) ? $f[0] : '';
        $store = trim(ProductContentSanitizer::stripFaqBlock((string) preg_replace($introPattern, '', $current)));

        $intro = isset($payload['intro'])
            ? self::INTRO_START.'<p>'.e((string) $payload['intro']).'</p>'.self::INTRO_END
            : $oldIntro;

        $body = isset($payload['description']) ? trim((string) $payload['description']) : $store;

        if (isset($payload['faq'])) {
            $faq = ProductContentSanitizer::FAQ_START.ProductContentSanitizer::faqHtml((array) $payload['faq'], $language).ProductContentSanitizer::FAQ_END;
        } else {
            $faq = $oldFaq;
        }

        return implode("\n", array_values(array_filter([$intro, $body, $faq], fn ($part) => $part !== '')));
    }

    protected function client(ShopifyConnection $connection): ShopifyClient
    {
        return new ShopifyClient($connection);
    }
}
