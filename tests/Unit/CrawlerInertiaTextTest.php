<?php

namespace Tests\Unit;

use App\Services\Crawler\SiteCrawlerService;
use PHPUnit\Framework\TestCase;

/** azarhoney.ir (Laravel/Inertia): متن صفحه داخل data-page است و HTML خالی است. */
class CrawlerInertiaTextTest extends TestCase
{
    public function test_reads_page_text_from_inertia_props_without_routes_or_tokens(): void
    {
        $json = json_encode(['component' => 'Main/Index', 'props' => [
            'csrfToken' => 'abc def ghi jkl',
            'ziggy' => ['routes' => ['shop.index' => ['uri' => 'shop products list']]],
            'site' => ['title' => 'آذرهانی | عسل طبیعی آذربایجان', 'logo' => '/img/logo.png', 'url' => 'https://azarhoney.ir'],
            'products' => [['name' => 'عسل چهل گیاه', 'description' => '<p>عسل طبیعی از زنبورستان</p>', 'image' => 'honey.webp', 'price' => 900000]],
        ]]);

        $text = SiteCrawlerService::inertiaText($json);

        $this->assertStringContainsString('آذرهانی | عسل طبیعی آذربایجان', $text);
        $this->assertStringContainsString('عسل طبیعی از زنبورستان', $text);
        $this->assertStringNotContainsString('shop products list', $text);
        $this->assertStringNotContainsString('abc def', $text);
        $this->assertStringNotContainsString('azarhoney.ir', $text);
        $this->assertSame('', SiteCrawlerService::inertiaText('not json'));
    }
}
