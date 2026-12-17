<?php

namespace Tests\Unit;

use App\Services\Products\PageProduct\PageProductContentGeneratorService as G;
use PHPUnit\Framework\TestCase;

class ProductKeywordFromTitleTest extends TestCase
{
    public function test_keyword_is_the_core_of_the_title(): void
    {
        $this->assertSame('الکل 96 درصد فام طب', G::keywordFromTitle('قیمت و خرید الکل 96 درصد فام طب'));
        $this->assertSame('الکل 96 درصد تقطیر خراسان', G::keywordFromTitle('قیمت الکل 96 درصد تقطیر خراسان | مصارف تخصصی'));
        $this->assertSame('چسب بینی 3M (میکروپور)', G::keywordFromTitle('خرید چسب بینی 3M (میکروپور) | بهترین انتخاب پس از جراحی'));
        $this->assertSame('گوشی سامسونگ A55', G::keywordFromTitle('گوشی سامسونگ A55 - فروشگاه'));
        $this->assertNull(G::keywordFromTitle('خرید لپ‌تاپ'));
    }
}
