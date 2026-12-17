<?php

namespace App\Support;

use Closure;

/**
 * آیا یک آدرس به اینترنت عمومی اشاره می‌کند (نه شبکه‌ی داخلی سرور)؛ جلوگیری از SSRF
 * وقتی سرور ما آدرسی را که کاربر یا یک صفحه‌ی وب داده درخواست می‌کند.
 */
final class PublicUrl
{
    /** @var (Closure(string): (list<string>|false))|null */
    private static ?Closure $resolver = null;

    public static function isSafe(string $url): bool
    {
        return self::pin($url) !== null;
    }

    /**
     * گزینه‌ی curl که هاست را به همان IPِ بررسی‌شده قفل می‌کند (تا DNS بین بررسی و درخواست عوض نشود)،
     * یا null اگر آدرس عمومی نیست. برای هاستی که خودش IP است آرایه‌ی خالی برمی‌گردد.
     *
     * @return array<int, mixed>|null
     */
    public static function pin(string $url): ?array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''), '[]');

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ips = $literal ? [$host] : (self::$resolver ?? fn (string $h) => gethostbynamel($h))($host);

        // هاستی که resolve نشد، یا هر IPِ داخلی/رزروشده در میان رکوردهایش
        if (! $ips) {
            return null;
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return null;
            }
        }

        if ($literal) {
            return [];
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        return [CURLOPT_RESOLVE => [$host.':'.$port.':'.$ips[0]]];
    }

    /** فقط برای تست: DNS واقعی را جایگزین می‌کند (null = برگشت به DNS واقعی). */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }
}
