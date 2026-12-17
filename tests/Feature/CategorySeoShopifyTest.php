<?php

namespace Tests\Feature;

use App\Models\ShopifyConnection;
use App\Models\Site;
use App\Models\SiteTaxonomyTerm;
use App\Models\Taxonomy\TaxonomySeoOptimization;
use App\Models\User;
use App\Services\Products\PageProduct\ProductContentSanitizer;
use App\Services\Shopify\ShopifyCollectionTerms;
use App\Services\Taxonomy\CategorySeoPublishService;
use App\Services\Wp\Taxonomy\TaxonomyTermsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CategorySeoShopifyTest extends TestCase
{
    use RefreshDatabase;

    private function store(): Site
    {
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'demo.com', 'url' => 'https://demo.com', 'language' => 'en', 'language_confidence' => 90]);
        ShopifyConnection::forceCreate([
            'site_id' => $site->id, 'shop_domain' => 'demo.myshopify.com', 'access_token' => 'tok',
            'shop_url' => 'https://demo.com', 'status' => 'connected',
        ]);

        return $site->fresh();
    }

    public function test_shopify_collections_are_synced_as_terms(): void
    {
        Http::fake(['demo.myshopify.com/*' => Http::response(['data' => ['collections' => [
            'nodes' => [
                ['id' => 'gid://shopify/Collection/11', 'legacyResourceId' => '11', 'title' => 'Summer', 'handle' => 'summer',
                    'descriptionHtml' => '<p>Hot</p>', 'seo' => ['title' => 'Summer deals', 'description' => null], 'productsCount' => ['count' => 7]],
            ],
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
        ]]])]);

        $site = $this->store();
        $service = app(TaxonomyTermsService::class);

        $this->assertNull($service->unavailableReason($site));
        $this->assertSame(['taxonomies' => 1, 'terms' => 1], $service->sync($site));

        $term = SiteTaxonomyTerm::where('site_id', $site->id)->sole();
        $this->assertSame(ShopifyCollectionTerms::TAXONOMY, $term->taxonomy);
        $this->assertSame(11, $term->external_id);
        $this->assertSame('https://demo.com/collections/summer', $term->url);
        $this->assertSame(7, $term->items_count);
        $this->assertSame('Summer deals', $term->meta_title);
        $this->assertSame('Collections', $term->label());
    }

    public function test_approved_fields_are_written_to_the_collection(): void
    {
        $site = $this->store();
        $term = SiteTaxonomyTerm::create([
            'site_id' => $site->id, 'taxonomy' => ShopifyCollectionTerms::TAXONOMY, 'external_id' => 11,
            'name' => 'Summer', 'slug' => 'summer', 'url' => 'https://demo.com/collections/summer',
        ]);
        $optimization = TaxonomySeoOptimization::forceCreate([
            'token' => (string) Str::ulid(), 'site_id' => $site->id, 'site_taxonomy_term_id' => $term->id,
            'status' => TaxonomySeoOptimization::STATUS_APPROVED,
            'approved_fields' => ['intro', 'faq', 'seo_title', 'focus_keyword'],
            'result' => [
                'intro' => 'Light pieces for hot days.',
                'faq' => [['question' => 'Do you ship abroad', 'answer' => 'Yes, worldwide.']],
                'seo_title' => 'Summer collection',
                'focus_keyword' => 'summer clothes',
            ],
        ]);

        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = json_decode($request->body(), true);

            if (str_contains((string) $request['query'], 'collectionUpdate')) {
                return Http::response(['data' => ['collectionUpdate' => ['collection' => ['id' => 'gid://shopify/Collection/11'], 'userErrors' => []]]]);
            }

            return Http::response(['data' => ['collection' => [
                'id' => 'gid://shopify/Collection/11', 'legacyResourceId' => '11', 'title' => 'Summer', 'handle' => 'summer',
                'descriptionHtml' => '<p>Merchant text</p>', 'seo' => ['title' => 'Old', 'description' => 'Old description'], 'productsCount' => ['count' => 7],
            ]]]);
        });

        $result = app(CategorySeoPublishService::class)->publish($optimization->load('term', 'site'));

        $this->assertTrue($result['ok']);
        $update = collect($sent)->first(fn ($d) => str_contains((string) $d['query'], 'collectionUpdate'))['variables']['input'];
        $this->assertSame('gid://shopify/Collection/11', $update['id']);
        $this->assertSame(['title' => 'Summer collection', 'description' => 'Old description'], $update['seo']);
        $this->assertStringStartsWith(ShopifyCollectionTerms::INTRO_START.'<p>Light pieces for hot days.</p>', $update['descriptionHtml']);
        $this->assertStringContainsString('<p>Merchant text</p>', $update['descriptionHtml']);
        $this->assertStringContainsString('<h2>Frequently asked questions</h2><h3>Do you ship abroad?</h3>', $update['descriptionHtml']);

        $optimization->refresh();
        $this->assertSame(TaxonomySeoOptimization::STATUS_PUBLISHED, $optimization->status);
        $this->assertStringContainsString('focus keyword', (string) $optimization->publish_error);
        $this->assertSame('Summer collection', $term->fresh()->meta_title);
    }

    public function test_republishing_replaces_sevof_blocks_instead_of_duplicating_them(): void
    {
        $service = new ShopifyCollectionTerms;
        $first = $service->composeBody('<p>Store text</p>', ['intro' => 'One', 'faq' => [['question' => 'Q1?', 'answer' => 'A1']]], 'de');
        $second = $service->composeBody($first, ['intro' => 'Two'], 'de');

        $this->assertSame(1, substr_count($second, ShopifyCollectionTerms::INTRO_START));
        $this->assertSame(1, substr_count($second, ProductContentSanitizer::FAQ_START));
        $this->assertStringContainsString('<p>Two</p>', $second);
        $this->assertStringNotContainsString('<p>One</p>', $second);
        $this->assertStringContainsString('Häufig gestellte Fragen', $second);
        $this->assertStringContainsString('<p>Store text</p>', $second);

        $replaced = $service->composeBody($second, ['description' => '<h2>New</h2>'], 'de');
        $this->assertStringNotContainsString('Store text', $replaced);
        $this->assertStringContainsString('<p>Two</p>', $replaced);
    }
}
