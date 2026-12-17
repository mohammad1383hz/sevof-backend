<?php

namespace Tests\Unit;

use App\Services\Crawler\SiteCrawlerService;
use App\Services\SiteLanguageDetector;
use Tests\TestCase;

class SiteLanguageDetectionTest extends TestCase
{
    /** متن واقعی iranbato: فارسی + نام محصولات لاتین + کد JS نشت‌کرده (قبلاً en با ۲۳٪ تشخیص داده می‌شد). */
    private const PERSIAN_SHOP_WITH_LEAKED_JS = "ایران باتو | بهترین قیمت +ضمانت اصالت کالا. کنسول بازی PS4 Pro حافظه 1 ترابایت. "
        ."گوشی آیفون Apple iPhone 15 Pro Max Samsung Galaxy S24 Ultra 256GB Xbox Series S. "
        ."'; } } updateTimer(); countdownInterval = setInterval(updateTimer, 1000); } window.bakalaCountdown = bakalaCountdown; "
        ."var swiper_options = {slidesPerView: 4, spaceBetween: 10}; document.querySelector('.product_list').addEventListener('click', handleClick);";

    public function test_persian_shop_with_latin_products_and_leaked_code_is_persian_with_high_confidence(): void
    {
        $result = (new SiteLanguageDetector)->detect([['title' => '', 'content' => self::PERSIAN_SHOP_WITH_LEAKED_JS]]);

        $this->assertSame('fa', $result['code']);
        $this->assertGreaterThanOrEqual(70, $result['confidence']);
    }

    public function test_english_site_with_a_few_persian_words_stays_english(): void
    {
        $text = str_repeat('We sell handmade carpets and rugs shipped worldwide with free returns and a two year warranty. ', 6)
            .'فرش دستباف';

        $this->assertSame('en', (new SiteLanguageDetector)->detect([['title' => 'Handmade rugs', 'content' => $text]])['code']);
    }

    public function test_persian_site_declaring_arabic_stays_persian(): void
    {
        $detector = new SiteLanguageDetector;

        // Sevof: with too little text to tell, an Arabic-script site that declares Arabic is treated as Arabic
        $this->assertSame('ar', $detector->detect([['title' => 'بایر ایرانیان', 'content' => 'سقف عرشه']], '', 'ar', 'ar')['code']);

        // متن فارسی پر از کلمات مشترک با عربی و واژه‌های «ال»دار
        $text = str_repeat('فقط ورق عرشه فولادی با الزامات الکترود و گل‌میخ؛ حتی کل پروژه حرفه ای اجرا می‌شود. ', 5);
        $this->assertSame('fa', $detector->detect([['title' => 'سقف عرشه فولادی', 'content' => $text]], '', 'ar', 'ar')['code']);
    }

    public function test_real_arabic_site_stays_arabic(): void
    {
        $text = str_repeat('نحن شركة رائدة في مجال البناء التي تقدم خدمات الأسقف المعدنية على أعلى مستوى في المملكة. ', 5);

        $this->assertSame('ar', (new SiteLanguageDetector)->detect([['title' => 'الأسقف المعدنية', 'content' => $text]], '', 'ar')['code']);
    }

    public function test_crawler_drops_script_code_and_keeps_declared_language(): void
    {
        $html = '<html lang="fa-IR"><head><title>فروشگاه</title><script>var a = "</span>"; updateTimer(); countdownInterval = 1;</script>'
            .'<style>.x{color:red}</style></head><body><main><p>خرید کفش ورزشی اصل</p></main></body></html>';

        $page = (fn () => $this->extractPageData('https://shop.test/', $html, 'shop.test'))
            ->call($this->app->make(SiteCrawlerService::class))['content'];

        $this->assertSame('خرید کفش ورزشی اصل', $page['content']);
        $this->assertSame('fa-IR', $page['html_lang']);
    }

    public function test_crawler_skips_elementor_sections_hidden_on_every_device(): void
    {
        $html = '<html lang="fa-IR"><body><main><p>اجرای سقف عرشه فولادی</p>'
            .'<div class="e-con elementor-hidden-desktop elementor-hidden-tablet elementor-hidden-mobile"><h2>زراعة الشعر</h2><p>نقدم كافة خدمات طب الأسنان</p></div>'
            .'<div class="elementor-hidden-mobile"><p>فقط دسکتاپ</p></div></main></body></html>';

        $page = (fn () => $this->extractPageData('https://site.test/', $html, 'site.test'))
            ->call($this->app->make(SiteCrawlerService::class))['content'];

        $this->assertSame('اجرای سقف عرشه فولادی فقط دسکتاپ', $page['content']);
        $this->assertSame([], $page['headings']);
    }
}
