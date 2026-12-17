<?php

namespace Tests\Unit;

use App\Models\Article;
use App\Models\WordpressArticle;
use App\Services\Wp\ArticlePublishService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * مقاله‌ی منتشرشده باید در فهرست مطالب سایت ثبت شود، وگرنه مقاله‌های بعدی لینک داخلی نمی‌گیرند
 * (سایتی که همه‌ی محتوایش یوتیکسی است هیچ‌وقت چیزی برای لینک‌دادن نداشت).
 */
class PublishedArticleEntersLinkPoolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        (new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'))->setValue(null, []);

        Schema::create('site_wordpress_articles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('wp_post_id');
            $t->string('title');
            $t->string('url');
            $t->string('token', 26)->nullable();
            $t->boolean('managed')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'wp_post_id']);
        });
    }

    private function register(array $attributes): void
    {
        $service = (new ReflectionClass(ArticlePublishService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ArticlePublishService::class, 'registerForInternalLinks');
        $method->setAccessible(true);
        $method->invoke($service, new Article($attributes));
    }

    public function test_published_article_is_registered_as_a_sevof_post(): void
    {
        $this->register([
            'website_id' => 7,
            'wp_post_id' => 1141,
            'wp_permalink' => 'https://mag.example.com/a',
            'title' => 'راهنمای رزرو هتل',
            'publish_status' => 'published',
            'published_at' => '2026-12-12 09:00:00',
        ]);

        $row = WordpressArticle::firstOrFail();

        $this->assertSame(7, (int) $row->site_id);
        $this->assertSame(1141, (int) $row->wp_post_id);
        $this->assertSame('https://mag.example.com/a', $row->url);
        $this->assertTrue($row->managed, 'یوتیکسی بودن باید علامت بخورد تا «پست‌های قدیمی» آن را برندارد');
    }

    public function test_republishing_the_same_article_updates_the_same_row(): void
    {
        $base = [
            'website_id' => 7,
            'wp_post_id' => 1141,
            'wp_permalink' => 'https://mag.example.com/a',
            'title' => 'عنوان اول',
            'publish_status' => 'published',
        ];

        $this->register($base);
        $this->register(['title' => 'عنوان دوم'] + $base);

        $this->assertSame(1, WordpressArticle::count());
        $this->assertSame('عنوان دوم', WordpressArticle::firstOrFail()->title);
    }

    public function test_a_draft_or_a_post_without_permalink_is_not_registered(): void
    {
        $this->register([
            'website_id' => 7, 'wp_post_id' => 10, 'wp_permalink' => 'https://mag.example.com/b',
            'title' => 'پیش‌نویس', 'publish_status' => 'draft',
        ]);
        $this->register([
            'website_id' => 7, 'wp_post_id' => 11, 'wp_permalink' => null,
            'title' => 'بدون آدرس', 'publish_status' => 'published',
        ]);

        $this->assertSame(0, WordpressArticle::count());
    }
}
