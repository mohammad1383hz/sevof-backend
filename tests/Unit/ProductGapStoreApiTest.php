<?php

namespace Tests\Unit;

use App\Models\SiteProduct;
use App\Services\Products\PageProduct\PageProductGapDetectionService;
use Tests\TestCase;

/** محصولی که همه‌چیز دارد (مثل fixabzar.com/product/deca-fl1112) نباید «ندارد» گزارش شود. */
class ProductGapStoreApiTest extends TestCase
{
    private function snapshot(): array
    {
        $product = new SiteProduct([
            'name' => 'شارژر و استارتر دکا DECA مدل FL1112',
            'short_description' => '<p>شارژر و استارتر دکا مدل FL1112 ساخت ایتالیا با خروجی 6 و 12 ولت و وزن سبک</p>',
            'description' => '<h2>شارژر دکا</h2><h3 style="text-align: justify;"><strong>مشخصات</strong></h3><p style="text-align: justify;">'
                .str_repeat('متن توضیحات محصول ', 15).'</p>',
            // شکل واقعی Store API: ویژگی سراسری فقط terms دارد
            'raw_data' => json_encode([
                'attributes' => [
                    ['id' => 6, 'name' => 'وزن', 'taxonomy' => 'pa_weight', 'terms' => [['id' => 587, 'name' => '3.5 کیلوگرم']]],
                    ['id' => 11, 'name' => 'مدل ', 'taxonomy' => 'pa_model', 'terms' => [['id' => 580, 'name' => 'FL1112']]],
                ],
                'tags' => [],
            ]),
        ]);

        return app(PageProductGapDetectionService::class)->snapshot($product);
    }

    public function test_store_api_terms_count_as_specs(): void
    {
        $snap = $this->snapshot();

        $this->assertSame([['name' => 'وزن', 'value' => '3.5 کیلوگرم'], ['name' => 'مدل', 'value' => 'FL1112']], $snap['attributes']);
        $this->assertSame('FL1112', $snap['model']);
        $this->assertStringContainsString('<strong>مشخصات</strong>', $snap['style_sample']);
    }

    public function test_product_article_reads_store_api_terms(): void
    {
        $raw = ['attributes' => [['name' => 'وزن', 'taxonomy' => 'pa_weight', 'terms' => [['id' => 587, 'name' => '3.5 کیلوگرم']]]]];

        $publish = new \ReflectionMethod(\App\Services\Wp\ProductArticlePublishService::class, 'productSpecsFromRaw');
        $this->assertSame(
            [['label' => 'وزن', 'value' => '3.5 کیلوگرم']],
            $publish->invoke(app(\App\Services\Wp\ProductArticlePublishService::class), $raw)
        );

        $formatter = new class {
            use \App\Services\Products\Concerns\FormatsProductData;
        };
        $lines = new \ReflectionMethod($formatter, 'attributeLines');
        $this->assertSame(['وزن: 3.5 کیلوگرم'], $lines->invoke($formatter, new SiteProduct(['raw_data' => json_encode($raw)])));
    }

    public function test_public_page_is_enough_without_plugin(): void
    {
        $gaps = app(PageProductGapDetectionService::class);
        // تکه‌ی واقعی fixabzar.com/product/deca-fl1112 (Rank Math + قالب Bakala)
        $html = '<title>شارژر و استارتر دکا DECA مدل FL1112 ایتالیا</title>'
            .'<meta name="description" content="شارژر و استارتر دکا DECA مدل FL1112 با خروجی 6 و 12 ولت ساخت کشور ایتالیا می باشد و دارای قابلیت شارژر و استارت خودرو های سواری را دارد."/>'
            .'<div class="woocommerce-Tabs-panel woocommerce-Tabs-panel--additional_information panel"></div>'
            .'<a href="/faq/">پاسخ به پرسش‌های متداول</a>';
        $page = $gaps->pageSignals($html, 'شارژر و استارتر دکا DECA مدل FL1112');

        $snap = $this->snapshot();
        $snap['attributes'] = [];
        $snap['existing_seo'] = $page['seo'];
        $snap['page_has_specs'] = $page['has_specs'];
        $snap['page_has_faq'] = $page['has_faq'];
        $missing = $gaps->missing($snap, false);

        $this->assertSame([], array_intersect($missing, ['attributes', 'seo_title', 'meta_description', 'focus_keyword']));
        $this->assertContains('faq', $missing); // لینک FAQ فوتر، FAQ محصول نیست

        // قالب پیش‌فرض Yoast «نام - سایت» (imenalfa.com) عنوان درستی است
        $yoast = $gaps->pageSignals('<title>کلاه کوهنوردی اسکای لاین کایا سیفتی Kaya safety - ایمن آلفا</title>', 'کلاه کوهنوردی اسکای لاین کایا سیفتی Kaya safety');
        $this->assertNotSame('', $yoast['seo']['meta_title']);

        // فقط نام سایت و بدون متا → ناقص (کلمه‌ی کلیدی هم)
        $plain = $gaps->pageSignals('<title>ایمن آلفا</title>', 'شارژر دکا');
        $snap['existing_seo'] = $plain['seo'];
        $this->assertSame(['seo_title', 'meta_description', 'focus_keyword'], array_values(array_intersect($gaps->missing($snap, false), ['seo_title', 'meta_description', 'focus_keyword'])));
    }

    public function test_existing_seo_plugin_values_are_not_reported_missing(): void
    {
        $gaps = app(PageProductGapDetectionService::class);
        $snap = $this->snapshot();

        // پلاگین قدیمی: نامعلوم → مثل قبل ناقص
        $this->assertContains('seo_title', $gaps->missing($snap, false));

        $snap['existing_seo'] = ['meta_title' => 'عنوان', 'meta_description' => 'متا', 'focus_keyword' => 'شارژر دکا'];
        $missing = $gaps->missing($snap, false);

        $this->assertSame([], array_intersect($missing, ['attributes', 'seo_title', 'meta_description', 'focus_keyword']));
        $this->assertContains('tags', $missing);
        $this->assertContains('faq', $missing);
    }
}
