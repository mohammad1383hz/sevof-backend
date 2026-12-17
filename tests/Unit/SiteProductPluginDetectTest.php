<?php

namespace Tests\Unit;

use App\Models\SiteConnection;
use App\Services\Products\SiteProductService;
use Illuminate\Http\Client\Response;
use Tests\TestCase;

/** sabaled.com: Store API از بیرون جواب نداد، ولی افزونه‌ی وصل‌شده ووکامرس را دارد؛ نباید crawl شود. */
class SiteProductPluginDetectTest extends TestCase
{
    private function service(?string $pluginBody): SiteProductService
    {
        return new class($pluginBody) extends SiteProductService {
            public function __construct(private ?string $body) {}

            public function check(bool $connected): array
            {
                $this->plugin = $connected ? new SiteConnection : null;

                return [$this->pluginSeesWoocommerce(), $this->viaPlugin];
            }

            protected function pluginPool(array $requests): array
            {
                return array_map(fn () => $this->body === null ? null : new Response(new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], $this->body)), $requests);
            }
        };
    }

    public function test_connected_plugin_with_products_means_woocommerce_read_through_the_plugin(): void
    {
        $this->assertSame([true, true], $this->service('[{"id":1}]')->check(true));
    }

    public function test_no_plugin_or_no_store_keeps_the_old_answer(): void
    {
        $this->assertSame([false, false], $this->service('[{"id":1}]')->check(false));
        $this->assertSame([false, false], $this->service('{"code":"rest_no_route"}')->check(true));
        $this->assertSame([false, false], $this->service(null)->check(true));
    }
}
