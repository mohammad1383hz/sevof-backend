<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottlePerRoute;
use App\Jobs\Products\SyncSiteProductsJob;
use App\Models\AgentSetting;
use App\Models\Article;
use App\Models\ArticleIdea;
use App\Models\ProductArticle;
use App\Models\ShopifyConnection;
use App\Models\Site;
use App\Models\User;
use App\Services\Products\PageProduct\PageProductSeoPublisherResolver;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyArticleBuilder;
use App\Services\Shopify\ShopifyClient;
use App\Services\Shopify\ShopifyOAuthService;
use App\Services\Shopify\ShopifyProductArticlePublishService;
use App\Services\Shopify\ShopifyPublishService;
use App\Services\Shopify\ShopifyTokenService;
use App\Services\Wp\Taxonomy\TaxonomyTermsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Stores connected through the merchant's own Dev Dashboard app (Client ID + Secret), on the real schema. */
class ShopifyConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const SHOP = 'demo.myshopify.com';

    private const ID = '0123456789abcdef0123456789abcdef';

    private const SECRET = 'shpss_'.'0123456789abcdef0123456789abcdef';

    private const BLOG = 'gid://shopify/Blog/1';

    private User $user;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'shopify.redirect_uri' => 'https://api.sevof.com/api/v1/shopify/callback',
            'shopify.app_url' => 'https://api.sevof.com/api/v1/shopify/entry',
            'app.front_url' => 'https://app.sevof.com', 'cache.default' => 'array',
        ]);
        Http::preventStrayRequests();
        Bus::fake();

        $this->user = User::factory()->create();
        $this->site = Site::create(['user_id' => $this->user->id, 'name' => 'Demo', 'domain' => 'demo.com', 'url' => 'https://demo.com', 'language' => 'en', 'language_confidence' => 90]);
    }

    // ---------- helpers ----------

    private function api(string $method, string $path = '', array $data = [], ?User $as = null, ?Site $site = null)
    {
        return $this->actingAs($as ?? $this->user, 'sanctum')
            ->json($method, '/api/v1/sites/'.($site ?? $this->site)->getRouteKey().'/shopify'.$path, $data);
    }

    private function credentials(array $data = []): array
    {
        return $data + ['shop' => 'https://admin.shopify.com/store/demo', 'client_id' => self::ID, 'client_secret' => self::SECRET];
    }

    private function sign(array $query, string $secret = self::SECRET): string
    {
        ksort($query);
        $query['hmac'] = hash_hmac('sha256', urldecode(http_build_query($query)), $secret);

        return http_build_query($query);
    }

    private function state(string $authorizeUrl): string
    {
        parse_str((string) parse_url($authorizeUrl, PHP_URL_QUERY), $query);

        return $query['state'];
    }

    private function approve(string $state, string $secret = self::SECRET, array $query = [])
    {
        return $this->get('/api/v1/shopify/callback?'.$this->sign($query + ['shop' => self::SHOP, 'code' => 'abc', 'timestamp' => '1', 'state' => $state], $secret));
    }

    private function fakeShopify(string $scope = 'write_content,write_products,write_files', array $graphql = []): void
    {
        Http::fake([
            '*/admin/oauth/access_token' => Http::response(['access_token' => 'tok', 'scope' => $scope, 'expires_in' => 3600, 'refresh_token' => 'ref', 'refresh_token_expires_in' => 7776000]),
            '*/graphql.json' => fn (Request $r) => Http::response(['data' => $graphql + [
                'shop' => ['name' => 'Demo Store', 'primaryDomain' => ['url' => 'https://demo.com']],
                'blogs' => ['nodes' => [['id' => self::BLOG, 'title' => 'News', 'handle' => 'news'], ['id' => 'gid://shopify/Blog/2', 'title' => 'Tips', 'handle' => 'tips']]],
                'webhookSubscriptionCreate' => ['userErrors' => []],
                'appUninstall' => ['userErrors' => []],
                'articleCreate' => ['userErrors' => [], 'article' => ['id' => 'gid://shopify/Article/9', 'handle' => 't', 'blog' => ['handle' => 'news']]],
                'articleUpdate' => ['userErrors' => [], 'article' => ['id' => 'gid://shopify/Article/9', 'handle' => 't', 'blog' => ['handle' => 'news']]],
            ]]),
        ]);
    }

    private function connect(array $attributes = [], ?Site $site = null): ShopifyConnection
    {
        $connection = ShopifyConnection::create($attributes + [
            'site_id' => ($site ?? $this->site)->id, 'shop_domain' => self::SHOP, 'shop_url' => 'https://demo.com', 'access_token' => 'tok',
            'client_id' => self::ID, 'client_secret' => self::SECRET, 'scopes' => 'write_content,write_products,write_files',
            'blog_id' => self::BLOG, 'status' => 'connected', 'installed_at' => now()->subDay(),
        ]);
        $this->site->unsetRelation('shopifyConnection');

        return $connection->fresh();
    }

    private function article(array $attributes = []): Article
    {
        $idea = ArticleIdea::create(['website_id' => $this->site->id, 'title' => 'T', 'entity_name' => 'T']);
        $article = Article::create($attributes + ['article_idea_id' => $idea->id, 'website_id' => $this->site->id, 'title' => 'T', 'status' => 'completed', 'wp_new_tags' => ['seo']]);

        return $article->fresh();
    }

    private function sent(string $mutation): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->body(), $mutation.'('))
            ->map(fn ($pair) => json_decode($pair[0]->body(), true)['variables'])->values()->all();
    }

    // ---------- connecting ----------

    public function test_setup_values(): void
    {
        $this->api('GET')->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('own_app.app_url', 'https://api.sevof.com/api/v1/shopify/entry')
            ->assertJsonPath('own_app.redirect_url', 'https://api.sevof.com/api/v1/shopify/callback')
            ->assertJsonPath('own_app.scopes.blog', 'read_content,write_content');
    }

    public function test_full_connection_flow(): void
    {
        $this->fakeShopify();

        $url = $this->api('POST', '/install', $this->credentials())->assertOk()->json('authorize_url');
        $this->assertStringStartsWith('https://'.self::SHOP.'/admin/oauth/authorize?client_id='.self::ID, $url);
        $this->assertStringNotContainsString('shpss_', $url);
        $this->assertSame(0, ShopifyConnection::count(), 'nothing is stored before the merchant approves');

        $this->approve($this->state($url))
            ->assertRedirect('https://app.sevof.com/sites/'.$this->site->token.'/dashboard?shopify=connected');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth/access_token') && $r->isForm()
            && $r['client_id'] === self::ID && $r['client_secret'] === self::SECRET && $r['code'] === 'abc' && $r['expiring'] === 1);

        $connection = ShopifyConnection::sole();
        $this->assertTrue($connection->usesOwnApp());
        $this->assertSame(self::SECRET, $connection->client_secret);
        $this->assertSame(self::BLOG, $connection->blog_id);
        Bus::assertDispatched(SyncSiteProductsJob::class);

        // The secret is encrypted at rest and never leaves the server.
        $row = json_encode(DB::table('shopify_connections')->first());
        $this->assertStringNotContainsString('shpss_', $row);
        $this->assertStringNotContainsString('shpss_', json_encode($connection));
        $this->assertStringNotContainsString('shpss_', $this->api('GET')->assertJsonPath('data.own_app', true)->getContent());
    }

    public function test_wrong_input_is_rejected_before_going_to_shopify(): void
    {
        // More requests than the limit allows; only validation is tested here.
        $this->withoutMiddleware(ThrottlePerRoute::class);

        foreach ([
            'shop' => ['evil.com', 'https://admin.shopify.com/store/', 'demo.myshopify.com.evil.com', ''],
            'client_id' => ['', 'short', "0123456789abcdef\n", ['x']],
            'client_secret' => ['', 'shpat_'.'0123456789abcdef0123456789abcdef', self::ID, ['x']],
            'access' => ['everything'],
        ] as $field => $values) {
            foreach ($values as $value) {
                $response = $this->api('POST', '/install', $this->credentials([$field => $value]));
                $value === "0123456789abcdef\n" // trimmed by Laravel, so it is a valid id
                    ? $response->assertOk()
                    : $response->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }
    }

    public function test_blog_only_access_asks_for_content_scopes_and_skips_products(): void
    {
        $this->fakeShopify('write_content');

        $url = $this->api('POST', '/install', $this->credentials(['access' => 'blog']))->json('authorize_url');
        $this->assertStringContainsString('scope='.urlencode('read_content,write_content').'&', $url);

        $this->approve($this->state($url))->assertRedirectContains('shopify=connected');
        Bus::assertNotDispatched(SyncSiteProductsJob::class);
        $this->api('GET')->assertJsonPath('data.products_access', false);

        $site = $this->site->fresh();
        $this->assertSame(ShopifyConnection::BLOG_ONLY_MESSAGE, app(PageProductSeoPublisherResolver::class)->unavailableReason($site, null));
        $this->assertSame(ShopifyConnection::BLOG_ONLY_MESSAGE, app(TaxonomyTermsService::class)->unavailableReason($site));

        // Reconnecting keeps the level unless the merchant asks for more.
        $this->assertStringContainsString('scope='.urlencode('read_content,write_content').'&', $this->api('POST', '/reconnect')->json('authorize_url'));
        $this->assertStringContainsString('write_products', $this->api('POST', '/reconnect', ['access' => 'full'])->json('authorize_url'));
    }

    public function test_failed_callbacks_return_to_the_site_with_a_code_and_store_nothing(): void
    {
        $this->fakeShopify('read_content');
        $start = fn () => $this->state($this->api('POST', '/install', $this->credentials())->json('authorize_url'));
        $error = fn (string $reason) => 'https://app.sevof.com/sites/'.$this->site->token.'/dashboard?shopify=error&reason='.$reason;

        $this->approve($start(), 'shpss_wrong')->assertRedirect($error('signature'));
        $this->approve($start(), query: ['shop' => 'other.myshopify.com'])->assertRedirect($error('expired'));
        $this->approve($start())->assertRedirect($error('scope'));

        $late = $start();
        $this->travel(16)->minutes();
        $this->approve($late)->assertRedirect($error('expired'));

        $this->assertSame(0, ShopifyConnection::count());
    }

    public function test_the_approval_can_be_used_once_and_a_forged_state_is_refused(): void
    {
        $this->fakeShopify();
        $state = $this->state($this->api('POST', '/install', $this->credentials())->json('authorize_url'));

        $this->approve($state)->assertRedirectContains('shopify=connected');
        $this->approve($state)->assertRedirectContains('reason=expired');

        // An empty secret must never verify.
        $this->approve('forged', '')->assertRedirect('https://app.sevof.com/dashboard?shopify=error&reason=expired');
        $this->get('/api/v1/shopify/callback?shop[]=x&state[]=y&hmac[]=z')->assertRedirect('https://app.sevof.com/dashboard?shopify=error&reason=expired');
    }

    public function test_a_failed_reconnect_keeps_the_working_connection(): void
    {
        $this->connect();
        Http::fake(['*/oauth/access_token' => Http::response(['error' => 'invalid_client'], 400)]);

        $state = $this->state($this->api('POST', '/install', $this->credentials(['client_id' => str_repeat('b', 32)]))->json('authorize_url'));
        $this->approve($state)->assertRedirectContains('reason=token');

        $this->assertSame(self::ID, ShopifyConnection::sole()->client_id);
        $this->assertSame('tok', ShopifyConnection::sole()->access_token);
    }

    public function test_connecting_another_store_forgets_the_old_stores_blog(): void
    {
        $this->connect(['shop_domain' => 'old.myshopify.com', 'blog_id' => 'gid://shopify/Blog/77', 'past_posts_total' => 5, 'author_name' => 'Jane']);
        $this->fakeShopify();

        $this->approve($this->state($this->api('POST', '/install', $this->credentials())->json('authorize_url')));

        $connection = ShopifyConnection::sole();
        $this->assertSame(self::BLOG, $connection->blog_id);
        $this->assertNull($connection->past_posts_total);
        $this->assertSame('Jane', $connection->author_name);
    }

    public function test_other_users_cannot_touch_the_connection(): void
    {
        $this->connect();
        $other = User::factory()->create();

        foreach ([['GET', ''], ['POST', '/install'], ['POST', '/reconnect'], ['GET', '/blogs'], ['PUT', '/settings'], ['POST', '/test'], ['POST', '/disconnect']] as [$method, $path]) {
            $this->api($method, $path, $this->credentials(), $other)->assertForbidden();
        }
    }

    // ---------- settings ----------

    public function test_blog_and_author_settings(): void
    {
        $connection = $this->connect();
        $this->fakeShopify();

        $this->api('GET', '/blogs')->assertOk()->assertJsonPath('data.1.title', 'Tips');
        $this->api('PUT', '/settings', ['blog_id' => 'gid://shopify/Blog/2', 'author_name' => ' <b>Jane</b> '])
            ->assertOk()->assertJsonPath('data.blog_id', 'gid://shopify/Blog/2')->assertJsonPath('data.author_name', 'Jane');
        $this->api('PUT', '/settings', ['blog_id' => 'gid://shopify/Blog/404'])->assertStatus(422)->assertJsonValidationErrors('blog_id');
        $this->api('PUT', '/settings', ['author_name' => ''])->assertOk()->assertJsonPath('data.author_name', null);

        // Only these two fields can be changed here.
        $this->api('PUT', '/settings', ['shop_domain' => 'evil.myshopify.com', 'access_token' => 'x'])->assertOk();
        $this->assertSame([self::SHOP, 'tok', 'gid://shopify/Blog/2'], [$connection->fresh()->shop_domain, $connection->fresh()->access_token, $connection->fresh()->blog_id]);
    }

    public function test_a_late_refresh_answer_never_replaces_a_newer_approval(): void
    {
        foreach ([[200, ['access_token' => 'stale', 'refresh_token' => 'stale']], [401, []]] as [$status, $body]) {
            foreach ([now()->subDay(), null] as $installedAt) {
                ShopifyConnection::query()->delete();
                $connection = $this->connect(['token_expires_at' => now()->subMinute(), 'refresh_token' => 'old', 'installed_at' => $installedAt]);
                Http::swap(new \Illuminate\Http\Client\Factory());
                Http::fake(function () use ($connection, $status, $body) {
                    // The merchant reconnects while Shopify is still answering.
                    ShopifyConnection::find($connection->id)->update(['access_token' => 'new', 'token_expires_at' => now()->addHour(), 'installed_at' => now()]);

                    return Http::response($body, $status);
                });

                $this->assertSame('new', app(ShopifyTokenService::class)->accessToken($connection));
                $this->assertSame(['new', null], [$connection->fresh()->access_token, $connection->fresh()->last_error]);
            }
        }
    }

    public function test_the_auto_publish_switch_keeps_autopilot_in_step(): void
    {
        $connection = $this->connect();

        $this->api('GET')->assertJsonPath('data.auto_publish', false);
        $this->api('PUT', '/settings', ['auto_publish' => true])->assertOk()->assertJsonPath('data.auto_publish', true);
        $this->assertTrue($connection->fresh()->autoPublishes());

        // Choosing drafts in the automation settings wins, and saving other settings leaves the switch alone.
        AgentSetting::where('site_id', $this->site->id)->sole()->update(['default_publish_status' => 'draft']);
        $this->api('GET')->assertJsonPath('data.auto_publish', false);
        $this->api('PUT', '/settings', ['author_name' => 'Jane'])->assertJsonPath('data.auto_publish', false);
        $this->assertSame('draft', AgentSetting::where('site_id', $this->site->id)->value('default_publish_status'));

        $this->api('PUT', '/settings', ['auto_publish' => true])->assertJsonPath('data.auto_publish', true);
        $this->api('PUT', '/settings', ['auto_publish' => false])->assertJsonPath('data.auto_publish', false);
        $this->assertSame('draft', AgentSetting::where('site_id', $this->site->id)->value('default_publish_status'));
        $this->api('PUT', '/settings', ['auto_publish' => 'maybe'])->assertStatus(422);
    }

    /** Stores connected through the former one-click Sevof app. */
    public function test_a_former_one_click_store_is_asked_for_its_own_app_and_can_switch(): void
    {
        $connection = $this->connect(['client_id' => null, 'client_secret' => null, 'refresh_token' => 'r', 'token_expires_at' => now()->subMinute(), 'author_name' => 'Jane']);
        Http::fake();

        $this->api('GET')->assertOk()->assertJsonPath('data.own_app', false)->assertJsonPath('data.last_error', ShopifyConnection::OWN_APP_NEEDED_MESSAGE);
        $this->api('POST', '/reconnect')->assertStatus(422)->assertJsonPath('message', ShopifyConnection::OWN_APP_NEEDED_MESSAGE);

        try {
            app(ShopifyTokenService::class)->accessToken($connection);
            $this->fail('Expected an exception.');
        } catch (ShopifyApiException $e) {
            $this->assertTrue($e->isUnauthorized());
        }
        Http::assertNothingSent();

        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->fakeShopify();
        $this->approve($this->state($this->api('POST', '/install', $this->credentials())->json('authorize_url')))->assertRedirectContains('shopify=connected');
        $this->api('GET')->assertJsonPath('data.own_app', true)->assertJsonPath('data.last_error', null)
            ->assertJsonPath('data.blog_id', self::BLOG)->assertJsonPath('data.author_name', 'Jane');
        $this->assertSame(1, ShopifyConnection::count());
    }

    // ---------- publishing ----------

    public function test_the_default_author_is_the_store_and_product_articles_follow_the_same_rules(): void
    {
        $this->connect(['shop_name' => 'Demo Store']);
        $this->fakeShopify();
        $this->api('GET', '')->assertOk()->assertJsonPath('data.default_author', 'Demo Store');

        $article = ProductArticle::create(['site_id' => $this->site->id, 'title' => 'Best shoes', 'status' => 'completed', 'product_ids' => []]);
        $service = app(ShopifyProductArticlePublishService::class);

        $this->assertTrue($service->publishLive($article->fresh())['ok']);
        $this->assertSame(['name' => 'Demo Store'], $this->sent('articleCreate')[0]['article']['author']);
        $this->assertTrue($service->publishLive($article->fresh())['ok']);
        $this->assertArrayNotHasKey('author', $this->sent('articleUpdate')[0]['article']);
    }

    public function test_new_articles_use_the_blog_and_author_and_updates_keep_the_merchants_changes(): void
    {
        $this->connect(['author_name' => 'Jane', 'blog_id' => 'gid://shopify/Blog/2']);
        $this->fakeShopify();
        $article = $this->article();
        $service = app(ShopifyPublishService::class);

        $this->assertTrue($service->publishLive($article)['ok']);
        $created = $this->sent('articleCreate')[0]['article'];
        $this->assertSame(['gid://shopify/Blog/2', ['name' => 'Jane'], ['seo'], true], [$created['blogId'], $created['author'], $created['tags'], $created['isPublished']]);

        $this->assertTrue($service->publishLive($article->fresh())['ok']);
        $updated = $this->sent('articleUpdate')[0]['article'];
        $this->assertArrayNotHasKey('author', $updated);
        $this->assertArrayNotHasKey('tags', $updated);
        $this->assertArrayNotHasKey('blogId', $updated);
    }

    public function test_a_deleted_blog_is_explained(): void
    {
        $this->connect();
        $this->fakeShopify(graphql: ['articleCreate' => ['article' => null, 'userErrors' => [['field' => ['article', 'blogId'], 'message' => 'Must reference an existing blog.']]]]);
        $article = $this->article();

        $this->assertFalse(app(ShopifyPublishService::class)->publishLive($article)['ok']);
        $this->assertStringContainsString('blog no longer exists', $article->fresh()->publish_error);
    }

    public function test_missing_permission_is_explained_even_though_shopify_answers_200(): void
    {
        $this->connect();
        Http::fake(['*' => Http::response(['errors' => [['message' => 'Access denied for articleCreate field.', 'extensions' => ['code' => 'ACCESS_DENIED']]]])]);
        $article = $this->article();

        $this->assertSame(403, app(ShopifyPublishService::class)->publishLive($article)['status_code']);
        $this->assertStringContainsString('missing a permission', $article->fresh()->publish_error);
    }

    public function test_images_work_without_the_files_permission(): void
    {
        Storage::fake('public', ['url' => 'https://api.sevof.com/storage']);
        Storage::disk('public')->put('articles/cover.webp', 'x');
        $connection = $this->connect(['scopes' => 'write_content']);
        $client = new ShopifyClient($connection);

        // No request is sent: Http::preventStrayRequests() would throw.
        $this->assertStringEndsWith('/storage/articles/cover.webp', ShopifyArticleBuilder::imageUrl('articles/cover.webp', $client, ''));
        $this->assertSame(
            ShopifyArticleBuilder::imageUrl('articles/cover.webp', $client, ''),
            ShopifyArticleBuilder::imageUrl(Storage::disk('public')->path('articles/cover.webp'), $client, ''),
        );
        $this->assertNull(ShopifyArticleBuilder::imageUrl('articles/missing.webp', $client, ''));
        $this->assertNull(ShopifyArticleBuilder::imageUrl(null, $client, ''));
    }

    // ---------- tokens ----------

    public function test_tokens_are_renewed_with_the_merchants_app(): void
    {
        $connection = $this->connect(['refresh_token' => 'r1', 'token_expires_at' => now()->subMinute()]);
        $this->fakeShopify('write_content');

        $this->assertSame('tok', app(ShopifyTokenService::class)->accessToken($connection));
        Http::assertSent(fn (Request $r) => $r->isForm() && $r['client_id'] === self::ID && $r['client_secret'] === self::SECRET && $r['grant_type'] === 'refresh_token');
        $this->assertFalse($connection->fresh()->can('write_products'), 'a permission removed in Shopify is noticed');
    }

    // ---------- requests signed by Shopify ----------

    private function webhook(string $topic, string $secret, array $headers = [])
    {
        return $this->call('POST', '/api/shopify/webhooks', server: $this->transformHeadersToServerVars($headers + [
            'X-Shopify-Topic' => $topic, 'X-Shopify-Shop-Domain' => self::SHOP, 'Content-Type' => 'application/json',
            'X-Shopify-Hmac-Sha256' => base64_encode(hash_hmac('sha256', '{}', $secret, true)),
        ]), content: '{}');
    }

    public function test_uninstall_only_removes_connections_of_that_app(): void
    {
        $second = Site::create(['user_id' => $this->user->id, 'domain' => 'b.com', 'url' => 'https://b.com']);
        $third = Site::create(['user_id' => $this->user->id, 'domain' => 'c.com', 'url' => 'https://c.com']);
        $own = $this->connect();
        $legacy = $this->connect(['client_id' => null, 'client_secret' => null], $second);
        $otherApp = $this->connect(['client_id' => str_repeat('c', 32), 'client_secret' => 'shpss_other'], $third);

        $this->webhook('app/uninstalled', 'shpss_unknown')->assertUnauthorized();
        $this->webhook('app/uninstalled', '')->assertUnauthorized();
        $this->assertSame(3, ShopifyConnection::count());

        $this->webhook('app/uninstalled', self::SECRET)->assertOk();
        $this->assertEqualsCanonicalizing([$legacy->id, $otherApp->id], ShopifyConnection::pluck('id')->all());

        $this->assertNull($own->fresh());
    }

    public function test_a_late_uninstall_webhook_does_not_remove_a_newer_connection(): void
    {
        $this->connect(['installed_at' => now()->subHours(2)]);

        $this->webhook('app/uninstalled', self::SECRET, ['X-Shopify-Triggered-At' => now()->subHours(3)->toIso8601String()])->assertOk();
        $this->webhook('shop/redact', self::SECRET, ['X-Shopify-Triggered-At' => now()->toIso8601String()])->assertOk();
        $this->assertSame(1, ShopifyConnection::count());

        $this->webhook('app/uninstalled', self::SECRET, ['X-Shopify-Triggered-At' => now()->toIso8601String()])->assertOk();
        $this->assertSame(0, ShopifyConnection::count());
    }

    public function test_disconnecting_one_site_keeps_the_app_for_another_site_of_the_same_store(): void
    {
        $second = Site::create(['user_id' => $this->user->id, 'domain' => 'b.com', 'url' => 'https://b.com']);
        $this->connect();
        $this->connect([], $second);
        $this->fakeShopify();
        $uninstalls = fn () => Http::recorded(fn (Request $r) => str_contains($r->body(), 'appUninstall'))->count();

        $this->api('POST', '/disconnect')->assertOk();
        $this->assertSame(0, $uninstalls());

        $this->api('POST', '/disconnect', site: $second)->assertOk();
        $this->assertSame(1, $uninstalls());
        $this->assertSame(0, ShopifyConnection::count());
    }

    public function test_app_url_for_own_apps(): void
    {
        $entry = fn (array $query, string $secret = self::SECRET) => $this->get('/api/v1/shopify/entry?'.$this->sign($query + ['shop' => self::SHOP], $secret));

        // Opened before the keys were entered in Sevof, or a bad signature: nothing about any site is revealed.
        $entry([])->assertRedirect('https://app.sevof.com/dashboard');
        $entry(['embedded' => '1'])->assertStatus(400);

        $this->connect();
        $entry([])->assertRedirect('https://app.sevof.com/sites/'.$this->site->token.'/dashboard');
        $entry([], 'shpss_wrong')->assertRedirect('https://app.sevof.com/dashboard');
        $entry(['embedded' => '1'])->assertOk()
            ->assertHeader('Content-Security-Policy', 'frame-ancestors https://'.self::SHOP.' https://admin.shopify.com;')
            ->assertSee('href="https://app.sevof.com/sites/'.$this->site->token.'/dashboard" target="_top"', false);
    }

    public function test_store_addresses(): void
    {
        $oauth = app(ShopifyOAuthService::class);

        foreach (['demo', 'https://admin.shopify.com/store/demo', 'admin.shopify.com/store/Demo/settings/apps?x=1', 'https://demo.myshopify.com/admin#a', 'demo.myshopify.com?x'] as $input) {
            $this->assertSame(self::SHOP, $oauth->normalizeShop($input), $input);
        }

        foreach (['https://admin.shopify.com', 'admin.shopify.com/store/', 'admin.shopify.com/store/evil.com', "demo.myshopify.com\n/x", 'demo.myshopify.com@evil.com', 'user@demo.myshopify.com', 'demo.myshopify.com:8080', '-demo'] as $input) {
            $this->assertNull($oauth->normalizeShop($input), $input);
        }
    }
}
