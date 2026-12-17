<?php

namespace Tests\Unit;

use App\Models\SiteProduct;
use App\Services\Wp\ArticlePublishService;
use PHPUnit\Framework\TestCase;

class ProductBannerHtmlTest extends TestCase
{
    public function test_banner_shows_the_product_image_name_and_link(): void
    {
        $product = (new SiteProduct)->forceFill([
            'name' => 'اکانت <ChatGPT> پلاس',
            'url' => 'https://oomoo.ir/shop/chatgpt-plus/',
            'images' => [['src' => 'https://oomoo.ir/wp-content/uploads/gpt.webp']],
        ]);

        $html = ArticlePublishService::productBannerHtml($product, 'اومو', 'fa');

        $this->assertStringContainsString('href="https://oomoo.ir/shop/chatgpt-plus/"', $html);
        $this->assertStringContainsString('src="https://oomoo.ir/wp-content/uploads/gpt.webp"', $html);
        $this->assertStringContainsString('اکانت &lt;ChatGPT&gt; پلاس', $html);
        $this->assertStringContainsString('از اومو تهیه کنید', $html);
    }

    public function test_banner_text_follows_the_site_language(): void
    {
        $product = (new SiteProduct)->forceFill([
            'name' => 'Trail Shoe',
            'url' => 'https://shop.example/products/trail-shoe',
            'images' => ['https://cdn.example/shoe.jpg'],
        ]);

        $en = ArticlePublishService::productBannerHtml($product, 'Acme');
        $this->assertStringContainsString('dir="ltr"', $en);
        $this->assertStringContainsString('Get "Trail Shoe" from Acme today.', $en);
        $this->assertStringContainsString('View &amp; buy', $en);

        $de = ArticlePublishService::productBannerHtml($product, 'Acme', 'de');
        $this->assertStringContainsString('Ansehen &amp; kaufen', $de);

        $ar = ArticlePublishService::productBannerHtml($product, 'Acme', 'ar');
        $this->assertStringContainsString('dir="rtl"', $ar);
    }

    public function test_product_without_a_usable_image_gets_no_product_banner(): void
    {
        $this->assertNull(ArticlePublishService::productImage((new SiteProduct)->forceFill(['images' => []])));
        $this->assertNull(ArticlePublishService::productImage((new SiteProduct)->forceFill(['images' => ['data:image/png;base64,xx']])));
        $this->assertSame('https://a.ir/x.jpg', ArticlePublishService::productImage((new SiteProduct)->forceFill(['images' => ['https://a.ir/x.jpg']])));
    }
}
