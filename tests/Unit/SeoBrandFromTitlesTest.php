<?php

namespace Tests\Unit;

use App\Services\SeoAudit\SeoAuditFixService;
use PHPUnit\Framework\TestCase;

/** crystaldatiss.com: عنوان‌های جدید باید با همان برند عنوان‌های فعلی سایت تمام شوند، نه نام قدیمی Rank Math. */
class SeoBrandFromTitlesTest extends TestCase
{
    public function test_brand_comes_from_the_site_titles_not_the_seo_plugin_site_name(): void
    {
        $titles = ['خرید شمعدان کریستال | کریستال داتیس', 'سینی استیل | کریستال داتیس', 'ظروف پذیرایی', 'فنجان لب طلا | کریستال داتیس'];

        $this->assertSame('کریستال داتیس', SeoAuditFixService::brandFromTitles($titles, 'کریستال داتیس', 'فروشگاه مبلمان'));
        // نام وردپرس پیش‌فرض است: رایج‌ترین انتهای عنوان‌ها
        $this->assertSame('کریستال داتیس', SeoAuditFixService::brandFromTitles($titles, 'WordPress', 'فروشگاه مبلمان'));
        // عنوان‌ها برندی ندارند: نام وردپرس، و اگر پیش‌فرض بود نام افزونه‌ی سئو
        $this->assertSame('نور', SeoAuditFixService::brandFromTitles(['خانه', 'تماس'], 'نور', 'فروشگاه'));
        $this->assertSame('فروشگاه نور', SeoAuditFixService::brandFromTitles([], 'وردپرس', 'فروشگاه نور'));
    }
}
