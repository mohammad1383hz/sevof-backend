<?php

namespace Tests\Unit;

use App\Services\AI\SiteAnalysisService;
use PHPUnit\Framework\TestCase;

/** himapainting.ir: مدل «اکسسوری» را «اکسوری» کپی کرد و یک آدرس دسته از خودش ساخت. */
class SiteAnalysisLinkFixTest extends TestCase
{
    public function test_links_are_snapped_to_real_urls_or_dropped(): void
    {
        $real = 'https://himapainting.ir/product-category/'.rawurlencode('اکسسوری').'/';
        $allowed = [$real, 'https://himapainting.ir/product-category/'.rawurlencode('دوره-های-آموزشی').'/'.rawurlencode('پکیج-آموزشی').'/', 'https://himapainting.ir/shop'];

        $parsed = [
            'primary_entity' => ['name' => 'فروشگاه', 'links' => [['url' => 'https://himapainting.ir/shop', 'title' => 'فروشگاه', 'priority' => 100]]],
            'core_entities' => [
                ['name' => 'اکسسوری', 'links' => [['url' => 'https://himapainting.ir/product-category/'.rawurlencode('اکسوری'), 'title' => 'اکسسوری', 'priority' => 100]]],
                ['name' => 'دوره طراحی چهره', 'links' => [['url' => 'https://himapainting.ir/product-category/'.rawurlencode('دوره-های-آموزشی').'/'.rawurlencode('طراحی-چهره'), 'title' => 'دوره', 'priority' => 100]]],
            ],
        ];

        $out = SiteAnalysisService::fixEntityLinks($parsed, $allowed);

        $this->assertSame('https://himapainting.ir/shop', $out['primary_entity']['links'][0]['url']);
        $this->assertSame($real, $out['core_entities'][0]['links'][0]['url']);
        $this->assertSame([], $out['core_entities'][1]['links']);
    }

    /** sinkoplus.ir: مدل از ۶ دسته‌ی منو «فلاش‌تانک توکار» را جا انداخت. */
    public function test_missing_top_level_menu_category_is_added(): void
    {
        $nav = "- سینک ظرفشویی : https://s.ir/c/sink\n  - سینک استیل : https://s.ir/c/sink/steel\n"
            ."- فلاش‌تانک توکار : https://s.ir/c/flush\n  - کلید تخلیه : https://s.ir/c/flush/plate\n"
            ."- فهرست (دسته‌بندی، بدون لینک مستقیم)\n- علاقه مندی : https://s.ir/wishlist";
        $parsed = [
            'primary_entity' => ['name' => 'سینک ظرفشویی', 'links' => [['url' => 'https://s.ir/c/sink/', 'title' => 'x', 'priority' => 100]]],
            'core_entities' => [],
        ];

        $out = SiteAnalysisService::addMissingMenuCategories($parsed, $nav);

        $this->assertSame(['فلاش‌تانک توکار'], array_column($out['core_entities'], 'name'));
        $this->assertSame('https://s.ir/c/flush', $out['core_entities'][0]['links'][0]['url']);
    }
}
