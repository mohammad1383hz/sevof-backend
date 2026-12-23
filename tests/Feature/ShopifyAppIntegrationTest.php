<?php

namespace Tests\Feature;

use App\Models\AgentSetting;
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
use Tests\TestCase;

/** The Shopify admin page and expiring tokens on the real schema, together with the SEO features. */
class ShopifyAppIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const SHOP = 'demo.myshopify.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['shopify.client_id' => 'client', 'shopify.client_secret' => 'shh']);
        Http::preventStrayRequests();
    }

    private function store(array $connection = []): Site
    {
        $site = Site::create(['user_id' => User::factory()->create()->id, 'domain' => 'demo.com', 'url' => 'https://demo.com', 'language' => 'en', 'language_confidence' => 90]);
        ShopifyConnection::create($connection + [
            'site_id' => $site->id, 'shop_domain' => self::SHOP, 'access_token' => 'old',
            'shop_url' => 'https://demo.com', 'status' => 'connected',
        ]);

        return $site->fresh();
    }

    private function sessionToken(): string
    {
        $encode = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $unsigned = $encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])).'.'.$encode(json_encode([
            'iss' => 'https://'.self::SHOP.'/admin', 'dest' => 'https://'.self::SHOP, 'aud' => 'client',
            'exp' => time() + 60, 'nbf' => time() - 1,
        ]));

        return $unsigned.'.'.$encode(hash_hmac('sha256', $unsigned, 'shh', true));
    }

    public function test_page_and_auto_publish_switch_work_on_the_real_schema(): void
    {
        $site = $this->store();

        $this->withToken($this->sessionToken())->getJson('/api/v1/shopify/app/overview')->assertOk()
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.auto_publish', false)
            ->assertJsonPath('data.autopilot.updates_articles', false)
            ->assertJsonPath('data.articles', []);

        $this->withToken($this->sessionToken())->putJson('/api/v1/shopify/app/auto-publish', ['enabled' => true])
            ->assertOk()->assertJsonPath('data.auto_publish', true);

        $setting = AgentSetting::where('site_id', $site->id)->sole();
        $this->assertSame('publish', $setting->default_publish_status);

        $setting->update(['refresh_enabled' => true]);
        $this->withToken($this->sessionToken())->getJson('/api/v1/shopify/app/overview')
            ->assertOk()->assertJsonPath('data.autopilot.updates_articles', true);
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

        return $this->withToken($this->sessionToken())->json($method, '/api/v1/shopify/app/'.$path, $data);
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
        $this->app('GET', 'collections')->assertOk()->assertJsonPath('data', []);
        $this->app('GET', 'collections/catalog')->assertOk()->assertJsonPath('data.0.name', 'Summer')->assertJsonPath('unavailable_reason', null);
        $this->app('GET', 'products')->assertOk();
        $this->app('GET', 'products/catalog')->assertOk();
        $this->app('GET', 'products/catalog/sync')->assertOk();
        $this->app('GET', 'past-articles')->assertOk()->assertJsonPath('connection.type', 'shopify');
        $this->app('GET', 'automation')->assertOk()->assertJsonPath('data.agent_enabled', false);
        $this->app('GET', 'topics')->assertOk()->assertJsonPath('data', []);
        $this->app('GET', 'keywords')->assertOk()->assertJsonPath('data.keywords', []);
    }

    public function test_a_merchant_can_edit_and_publish_a_suggestion_and_decide_on_topics(): void
    {
        Queue::fake();
        $site = $this->store();
        $term = SiteTaxonomyTerm::create(['site_id' => $site->id, 'taxonomy' => 'product_cat', 'external_id' => 11, 'name' => 'Summer', 'slug' => 'summer', 'items_count' => 4]);
        $suggestion = TaxonomySeoOptimization::create(['site_id' => $site->id, 'site_taxonomy_term_id' => $term->id, 'status' => 'ready', 'result' => ['seo_title' => 'Summer shoes']]);
        $idea = ArticleIdea::create(['website_id' => $site->id, 'title' => 'Shoe care', 'entity_name' => 'Shoes', 'awaiting_approval' => true]);

        $this->app('PATCH', "collections/{$suggestion->token}", ['seo_title' => 'Summer shoes and sandals'])->assertOk();
        $this->app('POST', "collections/{$suggestion->token}/approve", ['fields' => ['seo_title']])->assertStatus(202);
        $this->assertSame('approved', $suggestion->fresh()->status);
        $this->assertSame('Summer shoes and sandals', $suggestion->fresh()->result['seo_title']);

        $this->app('PATCH', "topics/{$idea->token}", ['autopilot_excluded' => false])->assertOk();
        $this->assertFalse((bool) $idea->fresh()->awaiting_approval);

        WebsiteEntity::create(['website_id' => $site->id, 'primary_entity' => ['name' => 'Shoes'], 'core_entities' => []]);
        $this->app('POST', 'keywords', ['keywords' => ['suede shoes']])->assertStatus(201);
        $keyword = $this->app('GET', 'keywords')->json('data.keywords.0.id');
        $this->app('DELETE', "keywords/{$keyword}")->assertOk();
        $this->app('GET', 'keywords')->assertJsonPath('data.keywords', []);
    }

    /** The token only proves which store is asking: ids of any other site must not work. */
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
            ['GET', "collections/{$collection->token}", []], ['PATCH', "collections/{$collection->token}", ['seo_title' => 'Y']], ['POST', "collections/{$collection->token}/approve", ['fields' => ['seo_title']]], ['POST', "collections/{$collection->token}/retry", []],
            ['GET', "products/{$product->token}", []], ['PATCH', "products/{$product->token}", ['seo_title' => 'Y']], ['POST', "products/{$product->token}/approve", ['fields' => ['seo_title']]], ['POST', "products/{$product->token}/retry", []],
            ['GET', "past-articles/{$post->token}", []], ['POST', "past-articles/{$post->token}/refresh", []],
            ['GET', "article-updates/{$refresh->token}", []], ['POST', "article-updates/{$refresh->token}/apply", []], ['POST', "article-updates/{$refresh->token}/revert", []], ['POST', "article-updates/{$refresh->token}/discard", []],
            ['PATCH', "topics/{$idea->token}", ['autopilot_excluded' => true]],
        ];
        foreach ($blocked as [$method, $path, $data]) {
            $this->assertContains($this->app($method, $path, $data)->status(), [403, 404], "$method $path");
        }
        $this->app('GET', 'seo-audit')->assertOk()->assertJsonPath('data.audit', null);
        Queue::assertNothingPushed();
        $this->assertSame(['seo_title' => 'X'], $collection->fresh()->result);
    }

    public function test_feature_routes_need_a_valid_token_and_a_connected_store(): void
    {
        Queue::fake(); // the first visit to past articles starts reading them
        foreach (['seo-audit', 'collections/catalog', 'products', 'past-articles', 'automation', 'topics', 'keywords'] as $path) {
            $this->getJson('/api/v1/shopify/app/'.$path)->assertUnauthorized();
            $this->withToken($this->sessionToken().'x')->getJson('/api/v1/shopify/app/'.$path)->assertUnauthorized();
            $this->app('GET', $path)->assertStatus(409)->assertJsonPath('code', 'not_connected');
            $this->flushHeaders();
        }
    }
}
