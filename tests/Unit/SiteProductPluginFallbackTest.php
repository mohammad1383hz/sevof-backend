<?php

namespace Tests\Unit;

use App\Models\Site;
use App\Models\SiteConnection;
use App\Services\Products\SiteProductService;
use App\Services\Wp\ArticlePublishService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteProductPluginFallbackTest extends TestCase
{
    private array $calls = [];

    private function service(?SiteConnection $connection): SiteProductService
    {
        $this->calls = [];
        $this->app->instance(ArticlePublishService::class, new class($this->calls) extends ArticlePublishService
        {
            public function __construct(private array &$calls) {}

            public function signedRequest(SiteConnection $connection, string $method, string $path, array $payload, string $signingPath): array
            {
                $this->calls[] = [$path, $signingPath];

                return ['ok' => true, 'status_code' => 200, 'body' => ['items' => [['id' => 7, 'permalink' => 'https://shop.ir/product/a/']], 'total' => 1, 'pages' => 1]];
            }
        });

        $service = app(SiteProductService::class);
        $site = ((new Site)->forceFill(['url' => 'https://shop.ir']))->setRelation('connection', $connection);
        (fn () => $this->resetHttp($site))->call($service);

        return $service;
    }

    private function detect(SiteProductService $service): bool
    {
        return (fn () => $this->detectWoocommerce((new Site)->forceFill(['url' => 'https://shop.ir'])))->call($service);
    }

    public function test_broken_store_api_falls_back_to_connected_plugin(): void
    {
        Http::fake(['*' => Http::response(['code' => 'woocommerce_rest_unknown_server_error'], 500)]);
        $service = $this->service((new SiteConnection)->forceFill(['status' => SiteConnection::STATUS_CONNECTED, 'wp_url' => 'https://shop.ir']));

        $this->assertTrue($this->detect($service));
        $this->assertSame(
            ['/index.php?rest_route=/sevof-connector/v1/store/products&per_page=1', 'sevof-connector/v1/store/products'],
            $this->calls[0]
        );

        // بعد از سوییچ، مستقیم به افزونه می‌رود و لیست + هدر تعداد صفحه مثل Store API است
        $res = (fn () => $this->getOne('https://shop.ir/wp-json/wc/store/v1/products/categories', ['page' => 2], 10, true))->call($service);
        $this->assertSame('sevof-connector/v1/store/products/categories', end($this->calls)[1]);
        $this->assertSame([['id' => 7, 'permalink' => 'https://shop.ir/product/a/']], $res->json());
        $this->assertSame('1', $res->header('X-WP-TotalPages'));
    }

    public function test_without_plugin_store_api_failure_stays_a_failure(): void
    {
        Http::fake(['*' => Http::response([], 500)]);
        $service = $this->service(null);

        $this->assertFalse($this->detect($service));
        $this->assertSame([], $this->calls);
    }

    public function test_non_store_requests_never_go_to_plugin(): void
    {
        $route = fn (array $r) => (fn () => $this->pluginRoute($r))->call(app(SiteProductService::class));

        $this->assertNull($route(['url' => 'https://shop.ir/wp-json/']));
        $this->assertNull($route(['url' => 'https://shop.ir/product/a/']));
        $this->assertSame(
            ['/index.php?rest_route=/sevof-connector/v1/store/products/12', 'sevof-connector/v1/store/products/12'],
            $route(['url' => 'https://shop.ir/wp-json/wc/store/v1/products/12'])
        );
        $this->assertSame(
            'sevof-connector/v1/store/products',
            $route(['url' => 'https://shop.ir/', 'query' => ['rest_route' => '/wc/store/v1/products', 'per_page' => 1]])[1]
        );
    }
}
