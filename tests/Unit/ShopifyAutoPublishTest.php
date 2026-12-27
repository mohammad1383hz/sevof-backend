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
use App\Services\Shopify\ShopifyArticleBuilder;
use App\Services\Shopify\ShopifyClient;
use App\Services\Shopify\ShopifyTokenService;
use App\Services\SubscriptionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Expiring access tokens and auto-publish. */
class ShopifyAutoPublishTest extends TestCase
{
    private const SHOP = 'demo.myshopify.com';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'app.front_url' => 'https://app.sevof.com',
            'cache.default' => 'array',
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
        (require base_path('database/migrations/2026_12_27_000001_add_own_app_to_shopify_connections.php'))->up();

        DB::table('users')->insert([['id' => 1], ['id' => 2]]);
        Site::create(['user_id' => 1, 'domain' => 'demo.com']);
        Site::create(['user_id' => 2, 'domain' => 'other.com']);
    }

    private function connect(array $attributes = []): ShopifyConnection
    {
        return ShopifyConnection::create($attributes + [
            'site_id' => 1, 'shop_domain' => self::SHOP, 'access_token' => 'old', 'status' => 'connected',
            'client_id' => 'client', 'client_secret' => 'shpss_x',
        ])->fresh();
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
}
