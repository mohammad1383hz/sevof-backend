<?php

namespace Tests\Unit;

use App\Models\Article;
use App\Models\Site;
use App\Models\WordpressArticle;
use App\Services\InternalLinkCandidates;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** مقاله‌ی یتیم (هیچ صفحه‌ای به آن لینک نداده) در فهرست پیشنهاد لینک داخلی بالاتر می‌آید. */
class OrphanInternalLinkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->timestamps();
        });
        Schema::create('sites', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('user_id');
            $t->string('domain');
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('articles', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('website_id');
            $t->string('title');
            $t->string('focus_keyword')->nullable();
            $t->string('publish_status')->nullable();
            $t->text('wp_permalink')->nullable();
            $t->text('mixin_url')->nullable();
            $t->text('shopfa_url')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        Schema::create('product_articles', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('site_id');
            $t->string('title');
            $t->string('publish_status')->nullable();
            $t->text('wp_permalink')->nullable();
            $t->text('mixin_url')->nullable();
            $t->text('shopfa_url')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        Schema::create('site_wordpress_articles', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->string('title');
            $t->text('url');
            $t->json('categories')->nullable();
            $t->json('tags')->nullable();
            $t->boolean('managed')->nullable();
            $t->boolean('editable')->nullable();
            $t->json('audit')->nullable();
            $t->timestamp('plugin_synced_at')->nullable();
            $t->timestamps();
        });
        Schema::create('search_console_page_metrics', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('page_hash');
            $t->integer('clicks')->default(0);
            $t->integer('previous_clicks')->nullable();
            $t->integer('impressions')->default(0);
            $t->integer('previous_impressions')->nullable();
            $t->float('position')->nullable();
            $t->float('previous_position')->nullable();
            $t->timestamps();
        });
    }

    public function test_orphan_sevof_article_outranks_a_linked_one(): void
    {
        $site = Site::create(['user_id' => 1, 'domain' => 'lamp.test']);

        $linked = Article::create([
            'website_id' => $site->id, 'title' => 'قیمت لوستر مدرن', 'publish_status' => 'published',
            'wp_permalink' => 'https://lamp.test/price', 'published_at' => now()->subYear(),
        ]);
        $orphan = Article::create([
            'website_id' => $site->id, 'title' => 'لوستر مدرن برای سقف کوتاه', 'publish_status' => 'published',
            'wp_permalink' => 'https://lamp.test/short-ceiling', 'published_at' => now()->subYear(),
        ]);

        // یک پست خود سایت که بررسی شده و فقط به مقاله‌ی اول لینک داده
        WordpressArticle::create([
            'site_id' => $site->id, 'wp_post_id' => 10, 'title' => 'راهنمای نور خانه', 'url' => 'https://lamp.test/guide',
            'managed' => false, 'editable' => true, 'audit' => ['internal_urls' => ['https://lamp.test/price']],
        ]);

        $candidates = app(InternalLinkCandidates::class)->forPage($site, 'https://lamp.test/other', 'لوستر مدرن');
        $byUrl = collect($candidates)->keyBy('url');

        $this->assertTrue($byUrl[$orphan->wp_permalink]['orphan']);
        $this->assertFalse($byUrl[$linked->wp_permalink]['orphan']);
        $this->assertSame($orphan->wp_permalink, collect($candidates)->first()['url']);
    }

    public function test_only_kind_returns_site_posts_only(): void
    {
        $site = Site::create(['user_id' => 1, 'domain' => 'lamp.test']);

        Article::create([
            'website_id' => $site->id, 'title' => 'قیمت لوستر مدرن', 'publish_status' => 'published',
            'wp_permalink' => 'https://lamp.test/price', 'published_at' => now()->subYear(),
        ]);
        WordpressArticle::create([
            'site_id' => $site->id, 'wp_post_id' => 10, 'title' => 'لوستر مدرن در پذیرایی', 'url' => 'https://lamp.test/guide',
            'managed' => false, 'editable' => true, 'audit' => ['internal_urls' => []],
        ]);

        $candidates = app(InternalLinkCandidates::class)->forPage($site, null, 'لوستر مدرن', onlyKind: 'post');

        $this->assertNotEmpty($candidates);
        $this->assertSame(['post'], collect($candidates)->pluck('kind')->unique()->values()->all());
    }
}
