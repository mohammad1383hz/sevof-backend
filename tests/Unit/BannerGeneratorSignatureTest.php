<?php

namespace Tests\Unit;

use App\Models\Site;
use App\Services\AI\BannerGeneratorService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** ۱۲ تا ۱۸ آذر: نوع Site بدون use بود (App\Services\AI\Site) و ساخت همه‌ی بنرها TypeError می‌داد. */
class BannerGeneratorSignatureTest extends TestCase
{
    public function test_generate_for_site_takes_the_site_model(): void
    {
        $type = (new ReflectionMethod(BannerGeneratorService::class, 'generateForSite'))->getParameters()[0]->getType();

        $this->assertSame(Site::class, $type?->getName());
    }
}
