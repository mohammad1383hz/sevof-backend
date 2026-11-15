<?php

namespace Tests\Unit;

use App\Jobs\Products\SyncSiteProductsJob;
use App\Models\ShopifyConnection;
use App\Models\Site;
use App\Services\Shopify\ShopifyOAuthService;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Tests\TestCase;

class ShopifyCallbackRedirectTest extends TestCase
{
    public function test_callback_redirects_to_the_site_public_token_not_its_numeric_id(): void
    {
        Bus::fake();
        config(['app.front_url' => 'https://app.sevof.com/']);

        $site = (new Site())->forceFill(['id' => 2, 'token' => '01jctestsitetoken0000000000']);
        $connection = (new ShopifyConnection())->forceFill(['site_id' => 2]);
        $connection->setRelation('site', $site);

        $this->mock(ShopifyOAuthService::class, fn ($mock) => $mock->shouldReceive('complete')->once()->andReturn($connection));

        $this->get('/api/v1/shopify/callback?shop=yyyy.myshopify.com')
            ->assertRedirect('https://app.sevof.com/sites/01jctestsitetoken0000000000/dashboard?shopify=connected');

        Bus::assertDispatched(SyncSiteProductsJob::class, fn (SyncSiteProductsJob $job) => $job->siteId === 2 && $job->force);
    }

    public function test_products_synced_at_is_a_date_so_the_sync_job_can_compare_it(): void
    {
        $site = (new Site())->forceFill(['products_synced_at' => '2026-11-15 01:36:08']);

        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $site->products_synced_at);
        $this->assertTrue($site->products_synced_at->lt(now()));
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
