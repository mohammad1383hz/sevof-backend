<?php

namespace Tests\Unit;

use App\Models\SiteProduct;
use App\Services\Products\SiteProductService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SiteProductKeepIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('site_products', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('category_id')->nullable();
            $t->json('category_ids')->nullable();
            $t->string('source')->nullable();
            $t->string('external_id')->nullable();
            $t->string('name')->nullable();
            $t->string('slug');
            $t->text('url')->nullable();
            $t->string('sku')->nullable();
            $t->text('description')->nullable();
            $t->text('short_description')->nullable();
            $t->decimal('price')->nullable();
            $t->decimal('regular_price')->nullable();
            $t->decimal('sale_price')->nullable();
            $t->string('currency')->nullable();
            $t->json('images')->nullable();
            $t->string('stock_status')->nullable();
            $t->boolean('is_manual')->default(false);
            $t->json('raw_data')->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'slug']);
        });
    }

    /** darmantakht.com: محصول خزیده‌شده بعد از اتصال ووکامرس همان id را نگه می‌دارد تا مقاله‌ی محصول نشکند. */
    public function test_a_crawled_product_keeps_its_id_when_woocommerce_sends_it(): void
    {
        $url = 'https://shop.ir/product/%d8%aa%d8%ae%d8%aa/';
        $crawled = SiteProduct::forceCreate(['site_id' => 1, 'source' => 'crawled', 'name' => 'تخت', 'slug' => md5($url), 'url' => $url]);

        $service = new class extends SiteProductService {
            public function __construct() {}

            public function save(array $rows): int
            {
                return $this->upsertProducts($rows);
            }
        };
        $service->save([
            ['site_id' => 1, 'source' => 'woocommerce', 'external_id' => '2265', 'name' => 'تخت برقی', 'slug' => 'تخت', 'url' => 'https://shop.ir/product/تخت'],
            ['site_id' => 1, 'source' => 'woocommerce', 'external_id' => '2266', 'name' => 'ویلچر', 'slug' => 'ویلچر', 'url' => 'https://shop.ir/product/ویلچر/'],
        ]);

        $this->assertSame(2, SiteProduct::count());
        $same = SiteProduct::find($crawled->id);
        $this->assertSame('woocommerce', $same->source);
        $this->assertSame('2265', $same->external_id);
        $this->assertSame('تخت', $same->slug);
    }
}
