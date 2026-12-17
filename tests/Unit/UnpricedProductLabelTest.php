<?php

namespace Tests\Unit;

use App\Models\SiteProduct;
use App\Services\Products\Concerns\FormatsProductData;
use Tests\TestCase;

/** فروشگاه حضوری بدون قیمت (mookanan.com): محصول بی‌قیمت جایگاه قیمتی ساختگی نمی‌گیرد. */
class UnpricedProductLabelTest extends TestCase
{
    public function test_unpriced_product_gets_no_cheapest_or_most_expensive_label(): void
    {
        $writer = new class {
            use FormatsProductData;

            public function label(int $i, int $total, ?SiteProduct $p = null): string
            {
                return $this->priceOrderLabel($i, $total, $p);
            }
        };

        $unpriced = (new SiteProduct)->forceFill(['price' => null]);
        $priced = (new SiteProduct)->forceFill(['price' => 1200000]);

        $this->assertStringContainsString('not listed', $writer->label(0, 3, $unpriced));
        $this->assertSame('cheapest of the group', $writer->label(0, 3, $priced));
        $this->assertSame('most expensive of the group', $writer->label(2, 3));
    }
}
