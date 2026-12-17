<?php

namespace App\Services\Taxonomy;

use App\Models\SiteTaxonomyTerm;
use App\Models\Taxonomy\TaxonomySeoOptimization;
use App\Services\Products\PageProduct\ProductContentSanitizer;
use App\Services\Shopify\ShopifyCollectionTerms;
use App\Support\ContentLanguage;
use App\Services\Wp\Taxonomy\TaxonomyTermsService;
use Illuminate\Support\Facades\Log;

/**
 * Sends the approved category / brand SEO result to the site and keeps the row's status.
 *
 * WordPress (plugin 1.1.0+): PUT sevof-connector/v1/taxonomies/terms/{term_id}
 *   payload keys: taxonomy, intro, description, faq, meta_title, meta_description, focus_keyword
 *   plugin response: updated_fields, replaced_existing, seo_plugin, seo_warning
 * Shopify: collectionUpdate through ShopifyCollectionTerms, which answers in the same shape.
 */
class CategorySeoPublishService
{
    /** Limits must match the plugin, otherwise the whole PUT is rejected with 400. */
    private const MAX_INTRO = 600;
    private const MAX_META_TITLE = 300;
    private const MAX_META_DESCRIPTION = 500;
    private const MAX_FOCUS_KEYWORD = 190;
    private const MAX_DESCRIPTION_BYTES = 200000;
    private const MAX_FAQ_ITEMS = 8;

    private const FIELD_LABELS = [
        'intro' => 'Short intro text',
        'description' => 'Full SEO text',
        'faq' => 'FAQ',
        'seo_title' => 'SEO title',
        'meta_description' => 'Meta description',
        'focus_keyword' => 'Focus keyword',
    ];

    public function __construct(
        protected TaxonomyTermsService $terms,
        protected ShopifyCollectionTerms $collections,
    ) {}

    /**
     * @return array{ok:bool, status_code?:int, body?:array|null, message?:string}
     */
    public function publish(TaxonomySeoOptimization $optimization): array
    {
        if (! in_array($optimization->status, [TaxonomySeoOptimization::STATUS_APPROVED, TaxonomySeoOptimization::STATUS_READY], true)) {
            return $this->fail($optimization, 'The result is not ready to publish yet.');
        }

        $term = $optimization->term;
        $site = $optimization->site;
        $shopify = $this->terms->shopify($site);
        $connection = $site->connection;

        if (! $term) {
            return $this->fail($optimization, 'This category is no longer on the site.');
        }

        if ($term->taxonomy === ShopifyCollectionTerms::TAXONOMY ? ! $shopify : ! $connection) {
            return $this->fail($optimization, $term->taxonomy === ShopifyCollectionTerms::TAXONOMY
                ? 'This store is not connected to Shopify anymore.'
                : 'This site is not connected to WordPress yet.');
        }

        $payload = $this->buildPayload($optimization, $term);

        if (count($payload) <= 2) {
            return $this->fail($optimization, 'There are no approved fields left to send.');
        }

        $optimization->update(['wp_sync_status' => 'syncing']);

        try {
            $result = $term->taxonomy === ShopifyCollectionTerms::TAXONOMY
                ? $this->collections->publish($shopify, $term, $payload, ContentLanguage::forSite($site))
                : $this->terms->update($connection, (int) $term->external_id, $payload);
        } catch (\Throwable $e) {
            $platform = $term->taxonomy === ShopifyCollectionTerms::TAXONOMY ? 'Shopify' : 'WordPress';

            return $this->fail($optimization, "Error communicating with {$platform}: ".mb_substr($e->getMessage(), 0, 300));
        }

        Log::info('category_seo.publish_result', [
            'optimization_id' => $optimization->id,
            'ok' => $result['ok'] ?? false,
            'status' => $result['status_code'] ?? null,
            'updated' => $result['body']['updated_fields'] ?? null,
        ]);

        if (! ($result['ok'] ?? false)) {
            $optimization->update([
                'status' => TaxonomySeoOptimization::STATUS_READY,
                'wp_sync_status' => 'failed',
                'publish_error' => mb_substr($this->errorMessage($result), 0, 500),
            ]);

            return $result;
        }

        $notes = $this->notes($payload, (array) ($result['body'] ?? []));

        $optimization->update([
            'status' => TaxonomySeoOptimization::STATUS_PUBLISHED,
            'wp_sync_status' => 'synced',
            'publish_error' => $notes === [] ? null : mb_substr(implode(' ', $notes), 0, 500),
            'published_at' => now(),
            'last_synced_at' => now(),
        ]);

        // Update the local copy too, so the page shows the right state without another sync
        $term->update(array_filter([
            'description' => (string) ($result['body']['description'] ?? '') ?: null,
            'meta_title' => $payload['meta_title'] ?? null,
            'meta_description' => $payload['meta_description'] ?? null,
            'focus_keyword' => $payload['focus_keyword'] ?? null,
        ], fn ($v) => $v !== null));

        return $result;
    }

    /**
     * Only the approved fields, with the plugin's limits.
     *
     * @return array<string, mixed>
     */
    protected function buildPayload(TaxonomySeoOptimization $optimization, SiteTaxonomyTerm $term): array
    {
        $result = (array) $optimization->result;
        $approved = (array) $optimization->approved_fields;
        $payload = ['payload_version' => 1, 'taxonomy' => $term->taxonomy];

        if (in_array('intro', $approved, true) && ! empty($result['intro'])) {
            $payload['intro'] = ProductContentSanitizer::limitAtWord(ProductContentSanitizer::plainLine((string) $result['intro']), self::MAX_INTRO);
        }

        if (in_array('description', $approved, true) && ! empty($result['description'])) {
            $html = (string) $result['description'];
            $payload['description'] = strlen($html) > self::MAX_DESCRIPTION_BYTES ? mb_strcut($html, 0, self::MAX_DESCRIPTION_BYTES) : $html;
        }

        if (in_array('faq', $approved, true) && ! empty($result['faq'])) {
            $payload['faq'] = array_slice(ProductContentSanitizer::faq((array) $result['faq'], self::MAX_FAQ_ITEMS), 0, self::MAX_FAQ_ITEMS);
            // WordPress plugin 1.1.0+ titles the FAQ block with this (in the site's content language)
            $payload['faq_heading'] = ContentLanguage::faqHeading(ContentLanguage::forSite($optimization->site));
        }

        if (in_array('seo_title', $approved, true) && ! empty($result['seo_title'])) {
            $payload['meta_title'] = ProductContentSanitizer::limitAtWord(ProductContentSanitizer::plainLine((string) $result['seo_title']), self::MAX_META_TITLE);
        }

        if (in_array('meta_description', $approved, true) && ! empty($result['meta_description'])) {
            $payload['meta_description'] = ProductContentSanitizer::limitAtWord(ProductContentSanitizer::plainLine((string) $result['meta_description']), self::MAX_META_DESCRIPTION);
        }

        if (in_array('focus_keyword', $approved, true) && ! empty($result['focus_keyword'])) {
            $payload['focus_keyword'] = ProductContentSanitizer::limitAtWord(ProductContentSanitizer::plainLine((string) $result['focus_keyword']), self::MAX_FOCUS_KEYWORD);
        }

        return $payload;
    }

    /**
     * Warnings to show the user (a field that was not saved, an unsupported SEO plugin).
     *
     * @return list<string>
     */
    protected function notes(array $payload, array $body): array
    {
        $notes = [];
        $updated = (array) ($body['updated_fields'] ?? []);

        $sent = array_values(array_intersect(
            ['intro', 'description', 'faq', 'meta_title', 'meta_description', 'focus_keyword'],
            array_keys($payload),
        ));

        $map = ['meta_title' => 'seo_title', 'meta_description' => 'meta_description'];
        $skipped = [];

        foreach ($sent as $key) {
            // Shopify explains the missing focus keyword in seo_warning
            if ($key === 'focus_keyword' && ($body['seo_plugin'] ?? null) === 'shopify') {
                continue;
            }

            if ($updated !== [] && ! in_array($key, $updated, true)) {
                $skipped[] = self::FIELD_LABELS[$map[$key] ?? $key] ?? $key;
            }
        }

        if ($skipped !== []) {
            $notes[] = 'These were not saved on the site: '.implode(', ', $skipped).'.';
        }

        if (! empty($body['seo_warning'])) {
            $notes[] = (string) $body['seo_warning'];
        }

        return $notes;
    }

    protected function errorMessage(array $result): string
    {
        return (string) (
            $result['body']['message']
            ?? $result['message']
            ?? 'Sending to the site failed.'
        );
    }

    /**
     * @return array{ok:bool, message:string}
     */
    protected function fail(TaxonomySeoOptimization $optimization, string $message): array
    {
        $optimization->update([
            'status' => TaxonomySeoOptimization::STATUS_READY,
            'wp_sync_status' => 'failed',
            'publish_error' => mb_substr($message, 0, 500),
        ]);

        return ['ok' => false, 'message' => $message];
    }
}
