<?php

namespace Tests\Unit;

use App\Services\Crawler\SiteCrawlerService;
use PHPUnit\Framework\TestCase;

/** bordarshib.com: صفحه‌ی اصلی فقط meta refresh به /fa است و وردپرس فارسی همان‌جاست. */
class CrawlerMetaRefreshTest extends TestCase
{
    public function test_meta_refresh_to_the_same_site_is_followed(): void
    {
        $html = '<html><head><meta http-equiv="refresh" content="0; url=http://bordarshib.com/fa"><title>bordarshib</title></head><body></body></html>';

        $this->assertSame('https://bordarshib.com/fa/', SiteCrawlerService::metaRefreshTarget($html, 'https://bordarshib.com'));
        $this->assertSame('https://www.shop.ir/fa/', SiteCrawlerService::metaRefreshTarget('<meta http-equiv="refresh" content="0;url=/fa/">', 'https://www.shop.ir'));
    }

    public function test_other_sites_and_real_pages_are_ignored(): void
    {
        $this->assertNull(SiteCrawlerService::metaRefreshTarget('<meta http-equiv="refresh" content="0; url=https://other.com/">', 'https://bordarshib.com'));
        $this->assertNull(SiteCrawlerService::metaRefreshTarget('<title>صفحه</title>'.str_repeat('x', 6000).'<meta http-equiv="refresh" content="300">', 'https://bordarshib.com'));
        $this->assertNull(SiteCrawlerService::metaRefreshTarget('<h1>خانه</h1>', 'https://bordarshib.com'));
    }
}
