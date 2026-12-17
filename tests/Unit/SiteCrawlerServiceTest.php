<?php

namespace Tests\Unit;

use App\Services\Crawler\SiteCrawlerService;
use Tests\TestCase;

class SiteCrawlerServiceTest extends TestCase
{
    public function test_normalizes_domain(): void
    {
        $service = app(SiteCrawlerService::class);

        $normalized = $service->normalizeDomain('www.Example.com/about');

        $this->assertSame('example.com', $normalized['domain']);
        $this->assertSame('https://example.com', $normalized['url']);
    }

    public function test_body_class_containing_nav_does_not_drop_page_text(): void
    {
        $html = '<html><body class="pls-mobile-bottom-navbar"><nav>منو</nav><div class="main"><h1>خرید طلا</h1><p>گردنبند و دستبند طلا</p></div></body></html>';

        $method = new \ReflectionMethod(SiteCrawlerService::class, 'extractPageData');
        $page = $method->invoke(app(SiteCrawlerService::class), 'https://example.com/', $html, 'example.com')['content'];

        $this->assertStringContainsString('گردنبند و دستبند طلا', $page['content']);
        $this->assertStringNotContainsString('منو', $page['content']);
    }
}
