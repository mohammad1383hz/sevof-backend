<?php

namespace Tests\Unit;

use App\Services\SeoAudit\SeoAuditService;
use PHPUnit\Framework\TestCase;

/** صفحه‌ی موقت ضدربات («Redirecting...» با کد ۲۰۰) نباید مثل صفحه‌ی واقعی تحلیل شود. */
class SeoAuditBotWallTest extends TestCase
{
    public function test_detects_placeholder_pages(): void
    {
        $this->assertTrue(SeoAuditService::isBotWall(['status' => 200, 'body' => '<html><head><title>Redirecting...</title></head><body></body></html>']));
        $this->assertTrue(SeoAuditService::isBotWall(['status' => 200, 'body' => '<title>Just a moment...</title>']));
        $this->assertTrue(SeoAuditService::isBotWall(['status' => 200, 'body' => '<script>document.cookie="a=1";location.reload();</script>']));
        // هاست موقتاً محدود کرده (parstajhizat.ir): صفحه خراب نیست، بعداً دوباره خوانده می‌شود
        $this->assertTrue(SeoAuditService::isBotWall(['status' => 418, 'body' => '']));
        $this->assertTrue(SeoAuditService::isBotWall(['status' => 429, 'body' => 'Too Many Requests']));
    }

    public function test_real_pages_are_not_walls(): void
    {
        $this->assertFalse(SeoAuditService::isBotWall(['status' => 200, 'body' => '<title>خرید تیغ بیستوری</title><h1>تیغ</h1>']));
        $this->assertFalse(SeoAuditService::isBotWall(['status' => 404, 'body' => '<title>Redirecting...</title>']));
        $this->assertFalse(SeoAuditService::isBotWall(['status' => 200, 'body' => '<title>Redirecting</title>'.str_repeat('x', 9000)]));
        $this->assertFalse(SeoAuditService::isBotWall(['status' => 200, 'body' => '<h1>x</h1><script>document.cookie="a";location.href="/";</script>']));
    }
}
