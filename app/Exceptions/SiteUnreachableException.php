<?php

namespace App\Exceptions;

use RuntimeException;

/** سایت فعلاً جواب نمی‌دهد یا ما را محدود کرده (429، فایروال، قطعی واسط)؛ چند دقیقه بعد دوباره قابل امتحان است. */
class SiteUnreachableException extends RuntimeException
{
    /**
     * خروجی signedRequest گذراست؟ (جواب نداد، یا محدودیت نرخ/ضدربات هاست)
     * 418 = چالش ضدربات LiteSpeed؛ اگر هر مورد را جدا «ناموفق» کنیم، ده‌ها درخواست پشت‌سرهم می‌رود و هاست IP را کامل می‌بندد (parstajhizat.ir).
     */
    public static function matches(array $result): bool
    {
        return ($result['transport'] ?? false) || in_array((int) ($result['status_code'] ?? 0), [408, 418, 429, 502, 503, 504], true);
    }
}
