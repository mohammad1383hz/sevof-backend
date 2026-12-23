<?php

namespace Tests\Feature;

use App\Models\AgentSetting;
use App\Models\ShopifyConnection;
use App\Models\Site;
use App\Models\SiteTaxonomyTerm;
use App\Models\User;
use App\Services\Wp\Taxonomy\TaxonomyTermsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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
}
