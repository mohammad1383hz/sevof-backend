<?php

namespace Tests\Unit;

use App\Contracts\ArticlePublisher;
use App\Contracts\ProductArticlePublisher;
use App\Models\Article;
use App\Models\ProductArticle;
use App\Models\Site;
use App\Models\User;
use App\Services\ArticlePublisherResolver;
use App\Services\ProductArticlePublisherResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Only the owner of the site may publish, remove or sync its articles and product articles. */
class ArticlePublishOwnershipTest extends TestCase
{
    private const OWNER = 1;

    private const OTHER = 2;

    private Site $site;

    private Site $otherSite;

    private Article $article;

    private ProductArticle $productArticle;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('sites', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->unique();
            $t->unsignedBigInteger('user_id');
            $t->string('domain')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('articles', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->unique();
            $t->unsignedBigInteger('website_id');
            $t->string('title');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->string('shopify_article_id')->nullable();
            $t->timestamps();
        });
        Schema::create('product_articles', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->unsignedBigInteger('site_id');
            $t->string('title');
            $t->timestamps();
        });

        DB::table('users')->insert([['id' => self::OWNER], ['id' => self::OTHER]]);
        $this->site = Site::create(['user_id' => self::OWNER, 'domain' => 'owner.com']);
        $this->otherSite = Site::create(['user_id' => self::OTHER, 'domain' => 'other.com']);
        $this->article = Article::create(['website_id' => $this->site->id, 'title' => 'Article']);
        $this->productArticle = ProductArticle::create(['site_id' => $this->site->id, 'title' => 'Product article']);
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function articleRoutes(): array
    {
        return [
            'publish' => ['POST', '', 'create', 'Article sent to WordPress.'],
            'remove' => ['DELETE', '', 'delete', 'Article removed from WordPress.'],
            'sync' => ['PATCH', '/sync', 'syncStatus', 'Article status synced with WordPress.'],
        ];
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function productArticleRoutes(): array
    {
        return [
            'publish' => ['POST', '', 'createProductArticle', 'Product article sent to WordPress.'],
            'remove' => ['DELETE', '', 'deleteProductArticle', 'Product article removed from WordPress.'],
            'sync' => ['POST', '/sync', 'syncProductArticleStatus', 'Product article status synced with WordPress.'],
        ];
    }

    #[DataProvider('articleRoutes')]
    public function test_another_user_cannot_touch_an_article(string $method, string $suffix): void
    {
        $this->neverPublishes(ArticlePublisherResolver::class);

        $this->signIn(self::OTHER)->json($method, $this->articleUrl($suffix))->assertForbidden();
    }

    #[DataProvider('articleRoutes')]
    public function test_article_of_a_deleted_site_is_refused(string $method, string $suffix): void
    {
        $this->neverPublishes(ArticlePublisherResolver::class);
        $this->site->delete();

        $this->signIn(self::OWNER)->json($method, $this->articleUrl($suffix))->assertForbidden();
    }

    #[DataProvider('articleRoutes')]
    public function test_owner_can_still_publish_remove_and_sync_an_article(string $method, string $suffix, string $call, string $message): void
    {
        $publisher = Mockery::mock(ArticlePublisher::class);
        $publisher->shouldReceive($call)->once()
            ->with(Mockery::on(fn (Article $a) => $a->is($this->article)))
            ->andReturn(['ok' => true]);
        $this->mock(ArticlePublisherResolver::class, fn ($mock) => $mock->shouldReceive('for')->once()->andReturn($publisher));

        $this->signIn(self::OWNER)->json($method, $this->articleUrl($suffix))
            ->assertOk()->assertExactJson(['message' => $message]);
    }

    #[DataProvider('productArticleRoutes')]
    public function test_another_user_cannot_touch_a_product_article(string $method, string $suffix): void
    {
        $this->neverPublishes(ProductArticlePublisherResolver::class);

        $this->signIn(self::OTHER)->json($method, $this->productArticleUrl($this->site, $suffix))->assertForbidden();
    }

    #[DataProvider('productArticleRoutes')]
    public function test_product_article_under_a_different_site_is_still_not_found(string $method, string $suffix): void
    {
        $this->neverPublishes(ProductArticlePublisherResolver::class);

        $this->signIn(self::OTHER)->json($method, $this->productArticleUrl($this->otherSite, $suffix))->assertNotFound();
    }

    #[DataProvider('productArticleRoutes')]
    public function test_owner_can_still_publish_remove_and_sync_a_product_article(string $method, string $suffix, string $call, string $message): void
    {
        $publisher = Mockery::mock(ProductArticlePublisher::class);
        $publisher->shouldReceive('target')->andReturn('WordPress');
        $publisher->shouldReceive('hasRemoteCopy')->andReturn(false);
        $publisher->shouldReceive($call)->once()
            ->with(Mockery::on(fn (ProductArticle $a) => $a->is($this->productArticle)))
            ->andReturn(['ok' => true]);
        $this->mock(ProductArticlePublisherResolver::class, fn ($mock) => $mock->shouldReceive('for')->once()->andReturn($publisher));

        $this->signIn(self::OWNER)->json($method, $this->productArticleUrl($this->site, $suffix))
            ->assertOk()->assertExactJson(['message' => $message]);
    }

    private function signIn(int $userId): static
    {
        return $this->actingAs(User::findOrFail($userId), 'sanctum');
    }

    private function neverPublishes(string $resolver): void
    {
        $this->mock($resolver, fn ($mock) => $mock->shouldNotReceive('for'));
    }

    private function articleUrl(string $suffix): string
    {
        return "/api/v1/articles/{$this->article->token}/wordpress{$suffix}";
    }

    private function productArticleUrl(Site $site, string $suffix): string
    {
        return "/api/v1/sites/{$site->token}/product-articles/{$this->productArticle->id}/publish{$suffix}";
    }
}
