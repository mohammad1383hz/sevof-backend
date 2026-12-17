<?php

namespace Tests\Unit;

use App\Models\Site;
use App\Services\AI\EntitySelectionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** Entityای که موضوع تازه نداشت، در دورهای بعد اتوماسیون دوباره انتخاب نمی‌شود (کردیت هدر نمی‌رود). */
class AutopilotEntityExhaustedTest extends TestCase
{
    public function test_exhausted_entity_is_skipped_until_all_are_exhausted(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Schema::create('article_ideas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('website_id');
            $t->string('entity_scope');
            $t->string('entity_name');
            $t->timestamps();
        });

        $shoe = ['name' => 'واکس کفش', 'scope' => 'core'];
        $vacuum = ['name' => 'جاروبرقی', 'scope' => 'primary'];
        // واکس کفش از همه دیرتر ایده گرفته، پس در حالت عادی انتخاب می‌شود
        DB::table('article_ideas')->insert([
            ['website_id' => 1, 'entity_scope' => 'core', 'entity_name' => 'واکس کفش', 'created_at' => '2026-01-01'],
            ['website_id' => 1, 'entity_scope' => 'primary', 'entity_name' => 'جاروبرقی', 'created_at' => '2026-06-01'],
        ]);

        $site = new Site;
        $site->id = 1;
        $svc = Mockery::mock(EntitySelectionService::class)->makePartial();
        $svc->shouldReceive('entitiesForSite')->andReturn([$shoe, $vacuum]);

        $this->assertSame('واکس کفش', $svc->pickAutomationEntity($site)['name']);

        EntitySelectionService::markExhausted($site, $shoe);
        $this->assertSame('جاروبرقی', $svc->pickAutomationEntity($site)['name']);

        // همه تمام شده باشند → باز هم یکی برمی‌گردد، نه خطا
        EntitySelectionService::markExhausted($site, $vacuum);
        $this->assertSame('واکس کفش', $svc->pickAutomationEntity($site)['name']);
    }
}
