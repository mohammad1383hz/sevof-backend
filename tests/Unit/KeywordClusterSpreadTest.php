<?php

namespace Tests\Unit;

use App\Services\AI\ContentResearchService;
use Tests\TestCase;

class KeywordClusterSpreadTest extends TestCase
{
    public function test_one_big_category_does_not_fill_every_slot(): void
    {
        $service = $this->app->make(ContentResearchService::class);
        $rows = collect([
            ['e' => 'جاروبرقی صنعتی', 'k' => 'v1'], ['e' => 'جاروبرقی صنعتی', 'k' => 'v2'], ['e' => 'جاروبرقی صنعتی', 'k' => 'v3'],
            ['e' => 'اسکرابر', 'k' => 's1'], ['e' => 'زمین شوی', 'k' => 'z1'], ['e' => 'اسکرابر', 'k' => 's2'],
        ]);

        $out = (fn () => $this->interleave($rows, fn ($r) => $r['e']))->call($service)->pluck('k')->all();

        $this->assertSame(['v1', 's1', 'z1', 'v2', 's2', 'v3'], $out);
    }

    public function test_query_is_matched_to_its_category(): void
    {
        $service = $this->app->make(ContentResearchService::class);
        $entities = collect(['جاروبرقی صنعتی', 'دستگاه اسکرابر']);

        $closest = fn (string $q) => (fn () => $this->closestEntity($q, $entities))->call($service);

        $this->assertSame('دستگاه اسکرابر', $closest('قیمت اسکرابر'));
        $this->assertSame('جاروبرقی صنعتی', $closest('خرید جاروبرقی صنعتی'));
        $this->assertSame('پولیش سنگ', $closest('پولیش سنگ'));
    }
}
