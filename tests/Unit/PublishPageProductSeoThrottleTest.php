<?php

namespace Tests\Unit;

use App\Jobs\Products\PageProduct\PublishPageProductSeoToWpJob;
use App\Models\PageProduct\PageProductSeoOptimization;
use App\Services\Wp\PageProduct\PageProductSeoWpPublishService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PublishPageProductSeoThrottleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            $this->markTestSkipped('needs sqlite :memory:');
        }

        config(['cache.default' => 'array']);
        Schema::create('page_product_seo_optimizations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('token')->nullable();
            $t->string('status');
            $t->string('wp_sync_status')->nullable();
            $t->text('publish_error')->nullable();
            $t->timestamps();
        });
    }

    private function service(int $status): PageProductSeoWpPublishService
    {
        return new class($status) extends PageProductSeoWpPublishService {
            public int $calls = 0;

            public function __construct(private int $status) {}

            public function updateProduct(PageProductSeoOptimization $o): array
            {
                $this->calls++;
                $o->update(['status' => PageProductSeoOptimization::STATUS_READY, 'wp_sync_status' => 'failed']);

                return ['ok' => false, 'status_code' => $this->status];
            }
        };
    }

    public function test_host_418_requeues_the_product_and_pauses_the_site(): void
    {
        $o = PageProductSeoOptimization::forceCreate(['site_id' => 7, 'status' => 'approved']);

        $job = (new PublishPageProductSeoToWpJob($o->id))->withFakeQueueInteractions();
        $job->handle($first = $this->service(418));
        $job->assertReleased(180);
        $this->assertSame('approved', $o->fresh()->status);
        $this->assertSame('syncing', $o->fresh()->wp_sync_status);

        // another product of the same site waits instead of hitting the host
        $other = (new PublishPageProductSeoToWpJob($o->id))->withFakeQueueInteractions();
        $other->handle($second = $this->service(200));
        $other->assertReleased();
        $this->assertSame(0, $second->calls);
    }

    public function test_after_the_deadline_the_418_failure_stays(): void
    {
        Cache::flush();
        $o = PageProductSeoOptimization::forceCreate(['site_id' => 8, 'status' => 'approved']);

        $job = (new PublishPageProductSeoToWpJob($o->id))->withFakeQueueInteractions();
        $job->deadline = time() - 1;
        $job->handle($this->service(418));

        $job->assertNotReleased();
        $this->assertSame('failed', $o->fresh()->wp_sync_status);
    }
}
