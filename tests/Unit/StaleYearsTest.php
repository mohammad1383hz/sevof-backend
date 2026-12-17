<?php

namespace Tests\Unit;

use App\Support\PostHtml;
use App\Support\StaleYears;
use PHPUnit\Framework\TestCase;

class StaleYearsTest extends TestCase
{
    private const TODAY = ['jalali_year' => 1405, 'gregorian_year' => 2026];

    public function test_only_the_year_may_change_and_only_to_the_current_year(): void
    {
        $this->assertSame(['1404' => '1405'], StaleYears::pairs('ترند ترین رنگ لیپ گلاس کیکو 1404', 'ترند ترین رنگ لیپ گلاس کیکو 1405', self::TODAY));
        $this->assertSame(['2025' => '2026'], StaleYears::pairs('معرفی رنگ های لیپ گلاس کیکو 2025', 'معرفی رنگ‌های لیپ گلاس کیکو 2026', self::TODAY));
        // رقم فارسی متن اصلی حفظ می‌شود
        $this->assertSame(['۱۴۰۴' => '۱۴۰۵'], StaleYears::pairs('بهترین گوشی‌های ۱۴۰۴', 'بهترین گوشی‌های 1405', self::TODAY));

        $this->assertNull(StaleYears::pairs('بهترین گوشی‌های 1404', 'بهترین موبایل‌های 1405', self::TODAY), 'word changed');
        $this->assertNull(StaleYears::pairs('بهترین گوشی‌های 1404', 'بهترین گوشی‌های 1406', self::TODAY), 'future year');
        $this->assertNull(StaleYears::pairs('بهترین گوشی‌های 1404', 'بهترین گوشی‌های 2026', self::TODAY), 'calendar switched');
        $this->assertNull(StaleYears::pairs('بهترین گوشی‌ها', 'بهترین گوشی‌های 1405', self::TODAY), 'year added');
        $this->assertNull(StaleYears::pairs('بهترین گوشی‌های 1405', 'بهترین گوشی‌های 1405', self::TODAY), 'nothing to change');
    }

    public function test_heading_key_ignores_section_type_and_spacing(): void
    {
        $this->assertSame(StaleYears::key('رنگ های کیکو ۱۴۰۴'), StaleYears::key("رنگ\u{200C}های  کیکو 1404 (section)"));
    }

    public function test_retitle_changes_only_the_first_heading_text(): void
    {
        $html = '<!-- wp:heading --><h2 class="wp-block-heading" id="h-2025">کیکو <strong>2025</strong></h2><!-- /wp:heading --><p>سال 2025 خوب بود.</p><h3>2025</h3>';

        $this->assertSame(
            '<!-- wp:heading --><h2 class="wp-block-heading" id="h-2025">کیکو <strong>2026</strong></h2><!-- /wp:heading --><p>سال 2025 خوب بود.</p><h3>2025</h3>',
            PostHtml::retitle($html, ['2025' => '2026']),
        );
    }
}
