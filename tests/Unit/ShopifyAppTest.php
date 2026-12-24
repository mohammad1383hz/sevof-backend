<?php

namespace Tests\Unit;

use App\Jobs\FinalizeArticleJob;
use App\Jobs\Products\FinalizeProductArticleJob;
use App\Jobs\PublishArticleJob;
use App\Jobs\PublishToShopifyJob;
use App\Models\Article;
use App\Models\ProductArticle;
use App\Models\ShopifyConnection;
use App\Models\Site;
use App\Services\AI\ArticleWriterService;
use App\Services\Products\ProductArticleWriterService;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyAppDashboardService;
use App\Services\Shopify\ShopifyArticleBuilder;
use App\Services\Shopify\ShopifyClient;
use App\Services\Shopify\ShopifyTokenService;
use App\Services\SubscriptionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The page inside Shopify admin: session tokens, expiring access tokens, auto-publish, article states, credit. */
class ShopifyAppTest extends TestCase
{
    private const SHOP = 'demo.myshopify.com';

    private const API = '/api/v1/shopify/app';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'app.front_url' => 'https://app.sevof.com',
            'cache.default' => 'array', 'shopify.client_id' => 'client', 'shopify.client_secret' => 'shh',
        ]);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        Bus::fake();

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('sites', function (Blueprint $t) {
            $t->id();
            $t->string('token')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->string('domain')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('agent_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->boolean('agent_enabled')->default(false);
            $t->string('default_publish_status')->default('draft');
            $t->string('content_model')->nullable(); // AgentSetting always writes its default
            $t->timestamps();
        });
        Schema::create('plans', function (Blueprint $t) {
            $t->id();
            $t->string('token')->nullable();
            $t->string('name');
            $t->string('slug');
            $t->boolean('is_free')->default(false);
            $t->integer('token_limit')->default(0);
            $t->decimal('credit')->default(0);
            $t->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('plan_id');
            $t->string('status');
            $t->integer('period_months')->default(1);
            $t->decimal('credit_limit')->nullable();
            $t->decimal('credit_used')->default(0);
            $t->integer('tokens_used')->default(0);
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->timestamps();
        });
        foreach (['articles' => 'website_id', 'product_articles' => 'site_id'] as $table => $siteColumn) {
            Schema::create($table, function (Blueprint $t) use ($table, $siteColumn) {
                $table === 'articles' ? $t->id() : $t->ulid('id')->primary();
                $t->string('token')->nullable();
                $t->unsignedBigInteger($siteColumn);
                $t->string('title')->nullable();
                $t->string('status')->default('pending');
                $t->string('publish_status')->nullable();
                $t->string('wp_sync_status')->nullable();
                $t->text('publish_error')->nullable();
                $t->timestamp('published_at')->nullable();
                $t->timestamps();
            });
        }
        (require base_path('database/migrations/2026_10_10_151419_create_shopify_connections.php'))->up();
        (require base_path('database/migrations/2026_12_23_000001_add_app_fields_to_shopify_connections.php'))->up();

        DB::table('users')->insert([['id' => 1], ['id' => 2]]);
        Site::create(['user_id' => 1, 'domain' => 'demo.com']);
        Site::create(['user_id' => 2, 'domain' => 'other.com']);
    }

    private function connect(array $attributes = []): ShopifyConnection
    {
        return ShopifyConnection::create($attributes + [
            'site_id' => 1, 'shop_domain' => self::SHOP, 'access_token' => 'old', 'status' => 'connected',
        ])->fresh();
    }

    private function token(array $claims = [], string $secret = 'shh', string $alg = 'HS256'): string
    {
        $encode = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $unsigned = $encode(json_encode(['alg' => $alg, 'typ' => 'JWT'])).'.'.$encode(json_encode($claims + [
            'iss' => 'https://'.self::SHOP.'/admin', 'dest' => 'https://'.self::SHOP, 'aud' => 'client',
            'exp' => time() + 60, 'nbf' => time() - 1,
        ]));

        return $unsigned.'.'.$encode(hash_hmac('sha256', $unsigned, $secret, true));
    }

    private function entryUrl(array $query): string
    {
        ksort($query);
        $query['hmac'] = hash_hmac('sha256', urldecode(http_build_query($query)), 'shh');

        return '/api/v1/shopify/entry?'.http_build_query($query);
    }

    public function test_entry_shows_the_page_in_admin_and_redirects_outside_it(): void
    {
        $this->get($this->entryUrl(['shop' => self::SHOP, 'embedded' => '1']))
            ->assertOk()
            ->assertHeader('Content-Security-Policy', 'frame-ancestors https://'.self::SHOP.' https://admin.shopify.com;')
            ->assertSee('<meta name="shopify-api-key" content="client">', false)
            ->assertSee('<script src="https://app.sevof.com/shopify-app/app.js"></script>', false);

        $this->get($this->entryUrl(['shop' => self::SHOP]))
            ->assertRedirect('https://app.sevof.com/shopify/connect?shop='.self::SHOP);

        $this->get('/api/v1/shopify/entry?embedded=1&hmac=bad&shop='.self::SHOP)->assertStatus(400);
    }

    public function test_bad_session_tokens_are_rejected(): void
    {
        $this->connect();
        $bad = [
            'none' => null,
            'garbage' => 'a.b.c',
            'wrong secret' => $this->token(secret: 'other'),
            'wrong alg' => $this->token(alg: 'none'),
            'expired' => $this->token(['exp' => time() - 60]),
            'not yet valid' => $this->token(['nbf' => time() + 60]),
            'other app' => $this->token(['aud' => 'other']),
            'issuer of another shop' => $this->token(['iss' => 'https://evil.myshopify.com/admin']),
            'not a shop' => $this->token(['dest' => 'https://evil.com', 'iss' => 'https://evil.com/admin']),
        ];

        foreach ($bad as $case => $token) {
            $response = $this->withHeaders($token ? ['Authorization' => "Bearer {$token}"] : [])->getJson(self::API.'/overview');
            $this->assertSame(401, $response->status(), $case);
            $response->assertHeader('X-Shopify-Retry-Invalid-Session-Request', '1');
        }
    }

    public function test_unconnected_store_gets_a_connect_link(): void
    {
        $this->withToken($this->token())->getJson(self::API.'/overview')->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.connect_url', 'https://app.sevof.com/shopify/connect?shop='.self::SHOP);

        $this->withToken($this->token())->putJson(self::API.'/auto-publish', ['enabled' => true])->assertStatus(409);
    }

    public function test_overview_shows_credit_and_only_this_sites_articles_newest_first(): void
    {
        $this->connect();
        DB::table('plans')->insert(['id' => 1, 'name' => 'Pro', 'slug' => 'pro', 'credit' => 100]);
        // 3-month plan: the limit is the subscription's own, not the plan's monthly credit.
        DB::table('subscriptions')->insert(['user_id' => 1, 'plan_id' => 1, 'status' => 'active', 'period_months' => 3,
            'credit_limit' => 300, 'credit_used' => 80.5, 'starts_at' => now(), 'ends_at' => now()->addDays(90)]);

        DB::table('articles')->insert([
            ['token' => 'mine', 'website_id' => 1, 'title' => 'Mine', 'status' => 'completed', 'created_at' => now()->subDay()],
            ['token' => 'theirs', 'website_id' => 2, 'title' => 'Theirs', 'status' => 'completed', 'created_at' => now()],
        ]);
        DB::table('product_articles')->insert(['id' => 'prod', 'site_id' => 1, 'title' => 'Product', 'status' => 'creating_brief', 'created_at' => now()]);

        $this->withToken($this->token())->getJson(self::API.'/overview')->assertOk()
            ->assertJsonPath('data.credit.remaining', 219.5)
            ->assertJsonPath('data.credit.limit', 300)
            ->assertJsonPath('data.auto_publish', false)
            ->assertJsonPath('data.articles.*.id', ['prod', 'mine'])
            ->assertJsonPath('data.articles.*.state', ['writing', 'ready']);
    }

    public function test_auto_publish_switch_and_draft_in_sevof_wins(): void
    {
        $connection = $this->connect();

        $this->withToken($this->token())->putJson(self::API.'/auto-publish', ['enabled' => true])
            ->assertOk()->assertJsonPath('data.auto_publish', true);
        $this->assertTrue($connection->fresh()->autoPublishes());

        DB::table('agent_settings')->update(['default_publish_status' => 'draft']);
        $this->assertFalse($connection->fresh()->autoPublishes());

        DB::table('agent_settings')->update(['default_publish_status' => 'publish']);
        $this->withToken($this->token())->putJson(self::API.'/auto-publish', ['enabled' => false])->assertOk();
        $this->assertFalse($connection->fresh()->autoPublishes());
        $this->assertSame('draft', DB::table('agent_settings')->value('default_publish_status'));
    }

    public function test_publish_is_queued_once_and_only_for_own_finished_articles(): void
    {
        $this->connect();
        DB::table('articles')->insert([
            ['token' => 'done', 'website_id' => 1, 'status' => 'completed', 'updated_at' => now()],
            ['token' => 'busy', 'website_id' => 1, 'status' => 'generating_sections', 'updated_at' => now()],
            ['token' => 'theirs', 'website_id' => 2, 'status' => 'completed', 'updated_at' => now()],
        ]);
        $publish = fn (string $id) => $this->withToken($this->token())->postJson(self::API."/articles/article/{$id}/publish");

        $publish('done')->assertStatus(202);
        $publish('done')->assertStatus(409);
        $publish('busy')->assertStatus(422);
        $publish('theirs')->assertNotFound();
        Bus::assertDispatchedTimes(PublishToShopifyJob::class, 1);

        // A publish whose worker died can be started again.
        DB::table('articles')->where('token', 'done')->update(['updated_at' => now()->subHour()]);
        $publish('done')->assertStatus(202);
    }

    public function test_expiring_token_is_refreshed_once_and_stored(): void
    {
        $connection = $this->connect(['refresh_token' => 'r1', 'token_expires_at' => now()->subMinute()]);
        Http::fake([
            '*/admin/oauth/access_token' => Http::response(['access_token' => 'new', 'expires_in' => 3600,
                'refresh_token' => 'r2', 'refresh_token_expires_in' => 7776000]),
            '*/graphql.json' => Http::response(['data' => ['shop' => ['name' => 'Demo']]]),
        ]);

        $client = new ShopifyClient($connection);
        $client->shop();
        $client->shop();

        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'oauth') && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'r1');
        Http::assertSent(fn ($r) => $r->hasHeader('X-Shopify-Access-Token', 'new'));
        $this->assertSame('r2', $connection->fresh()->refresh_token);
        $this->assertTrue($connection->fresh()->token_expires_at->isFuture());
    }

    public function test_permanent_tokens_keep_working_and_rejected_refresh_asks_to_reconnect(): void
    {
        $this->assertSame('old', app(ShopifyTokenService::class)->accessToken($this->connect()));

        ShopifyConnection::query()->delete();
        $connection = $this->connect(['refresh_token' => 'r1', 'token_expires_at' => now()->subMinute()]);
        Http::fake(['*' => Http::response(['error' => 'invalid_request'], 401)]);

        try {
            app(ShopifyTokenService::class)->accessToken($connection);
            $this->fail('Expected an exception.');
        } catch (ShopifyApiException $e) {
            $this->assertTrue($e->isUnauthorized());
            $this->assertStringContainsString('reconnect', $connection->fresh()->last_error);
        }
    }

    private function finalizeArticle(string $source): void
    {
        $image = base_path('composer.json'); // any file that exists on disk
        $article = Article::create(['website_id' => 1, 'title' => 'T', 'status' => 'generating_meta', 'source' => $source,
            'image_status' => 'generated', 'image_url' => 'x', 'image_path' => $image, 'image_count' => 1,
            'seo_reviewed_at' => now(), 'wp_category_id' => 1]);
        DB::table('article_sections')->insert(['article_id' => $article->id, 'heading' => 'H', 'type' => 'introduction',
            'content' => 'Text', 'status' => 'generated', 'position' => 1]);

        (new FinalizeArticleJob($article))->handle($this->mock(ArticleWriterService::class), app(SubscriptionService::class));
        $this->assertSame('completed', $article->fresh()->status);
    }

    private function finalizeProductArticle(): void
    {
        $article = ProductArticle::create(['site_id' => 1, 'title' => 'P', 'status' => 'generating_meta', 'image_status' => 'generated']);
        $writer = $this->mock(ProductArticleWriterService::class, fn ($mock) => $mock->shouldReceive('assemble')->andReturn('Text'));

        (new FinalizeProductArticleJob($article))->handle($writer);
        $this->assertSame('completed', $article->fresh()->status);
    }

    private function createFinalizeTables(): void
    {
        foreach (['article_sections' => 'article_id', 'product_article_sections' => 'product_article_id'] as $table => $key) {
            Schema::create($table, function (Blueprint $t) use ($key) {
                $t->id();
                $t->string($key);
                foreach (['token', 'heading', 'type', 'content', 'status'] as $column) {
                    $t->text($column)->nullable();
                }
                $t->integer('position')->default(0);
                $t->timestamps();
            });
        }
        foreach (['articles', 'product_articles'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                foreach (['source', 'image_status', 'image_url', 'image_path', 'image_count', 'image_gallery', 'seo_reviewed_at',
                    'wp_category_id', 'content', 'word_count', 'completed_at', 'error_message', 'article_idea_id'] as $column) {
                    $t->text($column)->nullable();
                }
            });
        }
    }

    public function test_finished_articles_are_published_only_when_auto_publish_is_on(): void
    {
        $this->createFinalizeTables();
        $connection = $this->connect();
        DB::table('agent_settings')->insert(['site_id' => 1, 'default_publish_status' => 'publish']);

        // Off: only autopilot articles are sent, the way they always were.
        $this->finalizeArticle('manual');
        $this->finalizeProductArticle();
        $this->finalizeArticle('agent');
        Bus::assertNotDispatched(PublishToShopifyJob::class);
        Bus::assertDispatchedTimes(PublishArticleJob::class, 1);

        $connection->update(['auto_publish' => true]);
        $this->finalizeArticle('manual');
        $this->finalizeProductArticle();
        $this->finalizeArticle('agent');
        Bus::assertDispatchedTimes(PublishToShopifyJob::class, 3);
        Bus::assertDispatchedTimes(PublishArticleJob::class, 1);
    }

    public function test_publish_job_makes_a_draft_live(): void
    {
        Schema::create('article_publish_logs', function (Blueprint $t) {
            $t->id();
            foreach (['article_id', 'site_id', 'action', 'status', 'wp_post_id', 'response', 'error_message'] as $column) {
                $t->text($column)->nullable();
            }
            $t->timestamps();
        });
        Schema::table('articles', fn (Blueprint $t) => $t->timestamp('last_synced_at')->nullable());
        $this->connect(['shop_url' => 'https://demo.com']);
        $article = Article::create(['website_id' => 1, 'title' => 'T', 'status' => 'completed',
            'publish_status' => 'draft', 'shopify_article_id' => 'gid://shopify/Article/1']);

        $this->mock(ShopifyArticleBuilder::class, fn ($mock) => $mock->shouldReceive('build')->once()
            ->andReturnUsing(fn ($article, $client, bool $published) => ['isPublished' => $published]));
        Http::fake(['*/graphql.json' => Http::response(['data' => ['articleUpdate' => ['userErrors' => [], 'article' => [
            'id' => 'gid://shopify/Article/1', 'handle' => 't', 'blog' => ['handle' => 'news']]]]])]);

        (new PublishToShopifyJob($article))->handle();

        Http::assertSent(fn ($r) => data_get(json_decode($r->body(), true), 'variables.article.isPublished') === true);
        $article->refresh();
        $this->assertSame('published', $article->publish_status);
        $this->assertSame('https://demo.com/blogs/news/t', $article->shopify_url);
    }

    #[DataProvider('states')]
    public function test_article_states(array $attributes, string $expected): void
    {
        $this->assertSame($expected, ShopifyAppDashboardService::state((new Article())->forceFill($attributes)));
    }

    public static function states(): array
    {
        $done = ['status' => 'completed', 'wp_sync_status' => 'synced', 'shopify_article_id' => 'gid://shopify/Article/1'];

        return [
            [['status' => 'pending'], 'queued'],
            [['status' => 'generating_meta'], 'writing'],
            [['status' => 'paused_credit'], 'paused_credit'],
            [['status' => 'failed'], 'failed'],
            [['status' => 'completed', 'wp_sync_status' => 'not_synced'], 'ready'],
            [['status' => 'completed', 'wp_sync_status' => 'synced', 'publish_status' => 'published'], 'ready'], // on WordPress only
            [['wp_sync_status' => 'syncing'] + $done, 'publishing'],
            [['wp_sync_status' => 'failed'] + $done, 'publish_failed'],
            [$done + ['publish_status' => 'draft'], 'draft'],
            [$done + ['publish_status' => 'published'], 'published'],
        ];
    }
}
