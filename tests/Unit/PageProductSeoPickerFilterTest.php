<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\Product\PageProduct\PageProductSeoController;
use App\Models\Site;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** فهرست انتخاب محصول: فیلتر بهینه‌شده/نشده/در حال بررسی، شمارش هر تب و مرتب‌سازی. */
class PageProductSeoPickerFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('sites', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable();
            $t->unsignedBigInteger('user_id');
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('site_connections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('shopify_connections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('shop_domain')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('site_products', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->decimal('price', 14, 2)->nullable();
            $t->string('currency')->nullable();
            $t->string('stock_status')->nullable();
            $t->text('images')->nullable();
            $t->timestamps();
        });
        Schema::create('page_product_seo_optimizations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('site_product_id');
            $t->string('status', 20);
            $t->text('error')->nullable();
            $t->string('wp_sync_status')->nullable();
            $t->text('publish_error')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });

        DB::table('sites')->insert(['id' => 1, 'user_id' => 7]);
        // ۱: منتشرشده | ۲: در حال بررسی (قبلاً هم منتشر شده) | ۳: خطا = بهینه‌نشده | ۴: بی‌نقص | ۵: هیچ
        foreach ([1 => 300, 2 => null, 3 => 100, 4 => 500, 5 => 200] as $id => $price) {
            DB::table('site_products')->insert(['id' => $id, 'site_id' => 1, 'name' => "p{$id}", 'price' => $price]);
        }
        foreach ([[1, 'published'], [2, 'published'], [2, 'ready'], [3, 'failed'], [4, 'skipped']] as [$p, $s]) {
            DB::table('page_product_seo_optimizations')->insert([
                'site_id' => 1, 'site_product_id' => $p, 'status' => $s, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $subs = \Mockery::mock(SubscriptionService::class);
        $subs->shouldReceive('hasActivePaidPlan')->andReturn(true);
        $this->app->instance(SubscriptionService::class, $subs);
    }

    private function fetch(array $query): array
    {
        $r = Request::create('/', 'GET', $query);
        $r->setUserResolver(fn () => (new User)->forceFill(['id' => 7]));

        return app(PageProductSeoController::class)
            ->products($r, Site::find(1), app(SubscriptionService::class))
            ->getData(true);
    }

    public function test_filters_counts_and_badges(): void
    {
        $all = $this->fetch([]);
        $this->assertSame(['all' => 5, 'not_optimized' => 2, 'in_progress' => 1, 'optimized' => 2], $all['meta']['counts']);
        $this->assertSame(
            [5 => 'none', 4 => 'optimized', 3 => 'none', 2 => 'in_progress', 1 => 'optimized'],
            collect($all['data'])->pluck('seo_status', 'id')->all()
        );

        $ids = fn (array $q) => collect($this->fetch($q)['data'])->pluck('id')->all();
        $this->assertSame([5, 3], $ids(['filter' => 'not_optimized']));
        $this->assertSame([4, 1], $ids(['filter' => 'optimized']));
        $this->assertSame([2], $ids(['filter' => 'in_progress']));
        $this->assertSame([5, 4, 3, 2, 1], $ids(['filter' => 'bogus']));
    }

    public function test_sorting(): void
    {
        $ids = fn (string $sort) => collect($this->fetch(['sort' => $sort])['data'])->pluck('id')->all();
        $this->assertSame([1, 2, 3, 4, 5], $ids('oldest'));
        $this->assertSame([4, 1, 5, 3, 2], $ids('price_desc')); // بدون قیمت آخر
        $this->assertSame([3, 5, 1, 4, 2], $ids('price_asc'));
    }
}
