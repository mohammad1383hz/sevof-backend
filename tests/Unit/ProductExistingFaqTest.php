<?php

namespace Tests\Unit;

use App\Services\Products\PageProduct\ProductContentSanitizer as S;
use PHPUnit\Framework\TestCase;

class ProductExistingFaqTest extends TestCase
{
    public function test_seller_faq_is_read_and_replaced_not_duplicated(): void
    {
        $html = '<p>معرفی چسب.</p><h2>سوالات متداول</h2><h3>آیا روی فلز می‌چسبد؟</h3><p>بله.</p>'
            .'<p><strong>زمان خشک شدن چقدر است؟</strong><br>حدود ۵ دقیقه.</p><h2>مشخصات</h2><p>وزن ۲۰ گرم</p>';

        $faq = S::existingFaq($html);

        $this->assertSame(['آیا روی فلز می‌چسبد؟', 'زمان خشک شدن چقدر است؟'], array_column($faq, 'question'));
        $this->assertSame('حدود ۵ دقیقه.', $faq[1]['answer']);
        $this->assertSame('<p>معرفی چسب.</p><h2>مشخصات</h2><p>وزن ۲۰ گرم</p>', S::stripSellerFaq($html));
    }

    /** shikkhaba.com: تیتر «سوال‌های رایج» خوانده نمی‌شد و یک «سوالات متداول» دوم ساخته شد. */
    public function test_other_faq_heading_forms_are_recognised(): void
    {
        foreach (['سوال‌های رایج', 'سوال های رایج', 'سوالهای متداول', 'سؤال‌ها متداول', 'سوالات متداول', 'پرسش‌های رایج'] as $heading) {
            $this->assertSame(1, preg_match(S::FAQ_HEADING_RE, $heading), $heading);
        }

        $html = '<h2>شستشو</h2><p>با آب سرد.</p><h2>سوال‌های رایج</h2><h3>برای تخت یک‌نفره هم مناسب است؟</h3><p>بله.</p>';
        $this->assertSame(['برای تخت یک‌نفره هم مناسب است؟'], array_column(S::existingFaq($html), 'question'));
    }

    public function test_text_without_faq_section_is_untouched(): void
    {
        $html = '<h2>چرا این چسب؟</h2><p>چون محکم است.</p>';

        $this->assertSame([], S::existingFaq($html));
        $this->assertSame($html, S::stripSellerFaq($html));
    }
}
