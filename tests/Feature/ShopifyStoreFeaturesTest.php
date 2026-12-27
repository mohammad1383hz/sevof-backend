<?php

namespace Tests\Feature;

use App\Models\ArticleIdea;
use App\Models\ArticleRefresh;
use App\Models\PageProduct\PageProductSeoOptimization;
use App\Models\SeoAudit;
use App\Models\ShopifyConnection;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\SiteTaxonomyTerm;
use App\Models\Taxonomy\TaxonomySeoOptimization;
use App\Models\User;
use App\Models\WebsiteEntity;
use App\Models\WordpressArticle;
use App\Services\Wp\Taxonomy\TaxonomyTermsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The panel's SEO features for a site connected to Shopify, on the real schema. */
class ShopifyStoreFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private const SHOP = 'demo.myshopify.com';

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    private function store(array $connection = []): Site
    {
        $site = Site::create(['user_id' => User::factory()->create()->id, 'domain' => 'demo.com', 'url' => 'https://demo.com', 'language' => 'en', 'language_confidence' => 90]);
        ShopifyConnection::create($connection + [
            'site_id' => $site->id, 'shop_domain' => self::SHOP, 'access_token' => 'old',
            'shop_url' => 'https://demo.com', 'status' => 'connected', 'client_id' => 'client', 'client_secret' => 'shpss_x',
        ]);

        return $this->site = $site->fresh();
    }

    public function test_an_expired_token_is_renewed_before_collections_are_synced(): void
    {
        $site = $this->store(['refresh_token' => 'refresh', 'token_expires_at' => now()->subMinute(), 'refresh_token_expires_at' => now()->addDays(60)]);

        Http::fake([
            self::SHOP.'/admin/oauth/access_token' => Http::response(['access_token' => 'new', 'expires_in' => 3600, 'refresh_token' => 'refresh2', 'refresh_token_expires_in' => 7776000]),
            self::SHOP.'/*' => Http::response(['data' => ['collections' => [
                'nodes' => [['id' => 'gid://shopify/Collection/11', 'legacyResourceId' => '11', 'title' => 'Summer', 'handle' => 'summer']],
                'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
            ]]]),
        ]);

        app(TaxonomyTermsService::class)->sync($site);

        $this->assertSame(1, SiteTaxonomyTerm::where('site_id', $site->id)->count());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'graphql') && $r->hasHeader('X-Shopify-Access-Token', 'new'));
        Http::assertNotSent(fn (Request $r) => $r->hasHeader('X-Shopify-Access-Token', 'old'));
        $this->assertSame('refresh2', $site->shopifyConnection->fresh()->refresh_token);
    }

    /** Collections use CHAR_LENGTH, which the in-memory test database does not have. */
    private function app(string $method, string $path, array $data = [])
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('CHAR_LENGTH', fn ($value) => mb_strlen((string) $value), 1);
        }

        return $this->actingAs($this->site->user, 'sanctum')->json($method, '/api/v1/sites/'.$this->site->getRouteKey().'/'.$path, $data);
    }

    private function audit(Site $site): SeoAudit
    {
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => $site->url, 'max_pages' => 20,
            'pages_crawled' => 2, 'score' => 71, 'summary' => [], 'finished_at' => now()]);
        $page = $audit->pages()->create(['url' => 'https://demo.com/products/boots', 'url_hash' => sha1('boots'), 'status_code' => 200, 'title' => 'Boots', 'data' => []]);
        $audit->issues()->create(['seo_audit_page_id' => $page->id, 'code' => 'title_short', 'category' => 'content', 'severity' => 'warning', 'details' => ['value' => 'Boots']]);

        return $audit;
    }

    public function test_every_screen_loads_the_data_of_the_connected_store(): void
    {
        Queue::fake(); // the first visit to past articles starts reading them
        $site = $this->store();
        $this->audit($site);
        SiteTaxonomyTerm::create(['site_id' => $site->id, 'taxonomy' => 'product_cat', 'external_id' => 11, 'name' => 'Summer', 'slug' => 'summer', 'url' => 'https://demo.com/collections/summer', 'items_count' => 4]);

        $this->app('GET', 'seo-audit')->assertOk()->assertJsonPath('data.audit.score', 71)
            // Shopify pages are fixed through the Admin API, so they count as fixable
            ->assertJsonPath('data.groups.0.code', 'title_short')->assertJsonPath('data.groups.0.fixable', 1);
        $this->app('GET', 'seo-audit/issues?code=title_short')->assertOk()->assertJsonPath('data.0.fix_via', 'shopify');
        $this->app('GET', 'category-seo')->assertOk()->assertJsonPath('data', []);
        $this->app('GET', 'category-seo/terms')->assertOk()->assertJsonPath('data.0.name', 'Summer')->assertJsonPath('unavailable_reason', null);
        $this->app('GET', 'page-product-seo')->assertOk();
        $this->app('GET', 'page-product-seo/products')->assertOk();
        $this->app('GET', 'page-product-seo/products/sync')->assertOk();
        $this->app('GET', 'past-articles')->assertOk()->assertJsonPath('connection.type', 'shopify');
        $this->app('GET', 'agent-settings')->assertOk()->assertJsonPath('data.agent_enabled', false);
        $this->app('GET', 'article-ideas')->assertOk()->assertJsonPath('data', []);
        $this->app('GET', 'manual-keywords')->assertOk()->assertJsonPath('data.keywords', []);
    }

    public function test_a_merchant_can_edit_and_publish_a_suggestion_and_decide_on_topics(): void
    {
        Queue::fake();
        $site = $this->store();
        $term = SiteTaxonomyTerm::create(['site_id' => $site->id, 'taxonomy' => 'product_cat', 'external_id' => 11, 'name' => 'Summer', 'slug' => 'summer', 'items_count' => 4]);
        $suggestion = TaxonomySeoOptimization::create(['site_id' => $site->id, 'site_taxonomy_term_id' => $term->id, 'status' => 'ready', 'result' => ['seo_title' => 'Summer shoes']]);
        $idea = ArticleIdea::create(['website_id' => $site->id, 'title' => 'Shoe care', 'entity_name' => 'Shoes', 'awaiting_approval' => true]);

        $this->app('PATCH', "category-seo/{$suggestion->token}", ['seo_title' => 'Summer shoes and sandals'])->assertOk();
        $this->app('POST', "category-seo/{$suggestion->token}/approve", ['fields' => ['seo_title']])->assertStatus(202);
        $this->assertSame('approved', $suggestion->fresh()->status);
        $this->assertSame('Summer shoes and sandals', $suggestion->fresh()->result['seo_title']);

        $this->app('PATCH', "article-ideas/{$idea->token}", ['autopilot_excluded' => false])->assertOk();
        $this->assertFalse((bool) $idea->fresh()->awaiting_approval);

        WebsiteEntity::create(['website_id' => $site->id, 'primary_entity' => ['name' => 'Shoes'], 'core_entities' => []]);
        $this->app('POST', 'manual-keywords', ['keywords' => ['suede shoes']])->assertStatus(201);
        $keyword = $this->app('GET', 'manual-keywords')->json('data.keywords.0.id');
        $this->app('DELETE', "manual-keywords/{$keyword}")->assertOk();
        $this->app('GET', 'manual-keywords')->assertJsonPath('data.keywords', []);
    }

    /** The URL names the site: ids that belong to any other site must not work with it. */
    public function test_a_store_cannot_reach_the_data_of_another_site(): void
    {
        Queue::fake();
        $this->store();
        $other = Site::create(['user_id' => User::factory()->create()->id, 'domain' => 'other.com', 'url' => 'https://other.com', 'language' => 'en', 'language_confidence' => 90]);
        $issue = $this->audit($other)->issues()->sole();
        $term = SiteTaxonomyTerm::create(['site_id' => $other->id, 'taxonomy' => 'product_cat', 'external_id' => 1, 'name' => 'X', 'slug' => 'x']);
        $collection = TaxonomySeoOptimization::create(['site_id' => $other->id, 'site_taxonomy_term_id' => $term->id, 'status' => 'ready', 'result' => ['seo_title' => 'X']]);
        $item = SiteProduct::create(['site_id' => $other->id, 'name' => 'X', 'slug' => 'x', 'external_id' => '1', 'source' => 'shopify']);
        $product = PageProductSeoOptimization::create(['site_id' => $other->id, 'site_product_id' => $item->id, 'status' => 'ready', 'result' => ['seo_title' => 'X']]);
        $post = WordpressArticle::create(['site_id' => $other->id, 'wp_post_id' => 5, 'title' => 'X', 'url' => 'https://other.com/x']);
        $refresh = ArticleRefresh::create(['site_id' => $other->id, 'wordpress_article_id' => $post->id, 'source' => ArticleRefresh::SOURCE_WP_POST, 'reason' => 'manual', 'status' => 'ready']);
        $idea = ArticleIdea::create(['website_id' => $other->id, 'title' => 'X', 'entity_name' => 'X']);

        $blocked = [
            ['POST', "seo-audit/issues/{$issue->id}/discard", []], ['POST', "seo-audit/issues/{$issue->id}/revert", []], ['POST', "seo-audit/issues/{$issue->id}/advice", []],
            ['GET', "category-seo/{$collection->token}", []], ['PATCH', "category-seo/{$collection->token}", ['seo_title' => 'Y']], ['POST', "category-seo/{$collection->token}/approve", ['fields' => ['seo_title']]], ['POST', "category-seo/{$collection->token}/retry", []],
            ['GET', "page-product-seo/{$product->token}", []], ['PATCH', "page-product-seo/{$product->token}", ['seo_title' => 'Y']], ['POST', "page-product-seo/{$product->token}/approve", ['fields' => ['seo_title']]], ['POST', "page-product-seo/{$product->token}/retry", []],
            ['GET', "past-articles/{$post->token}", []], ['POST', "past-articles/{$post->token}/refresh", []],
            ['GET', "article-refreshes/{$refresh->token}", []], ['POST', "article-refreshes/{$refresh->token}/apply", []], ['POST', "article-refreshes/{$refresh->token}/revert", []], ['POST', "article-refreshes/{$refresh->token}/discard", []],
            ['PATCH', "article-ideas/{$idea->token}", ['autopilot_excluded' => true]],
        ];
        foreach ($blocked as [$method, $path, $data]) {
            // throws when the path is wrong, which would also look like a 404 below
            Route::getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/sites/'.$this->site->getRouteKey().'/'.$path, $method));
            $this->assertContains($this->app($method, $path, $data)->status(), [403, 404], "$method $path");
        }
        $this->app('GET', 'seo-audit')->assertOk()->assertJsonPath('data.audit', null);
        Queue::assertNothingPushed();
        $this->assertSame(['seo_title' => 'X'], $collection->fresh()->result);
    }
}
