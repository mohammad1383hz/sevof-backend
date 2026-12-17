<?php

namespace App\Services\Wp;

use App\Exceptions\SiteUnreachableException;
use App\Exceptions\SeoFixSkippedException;
use App\Models\Site;
use App\Models\SiteConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * سئوی پایه‌ی کل سایت از طریق افزونه‌ی یوتیکس (۱.۱۰.۰ به بعد، مسیر site-seo):
 * دیده شدن در گوگل، شعار و نام سایت، عنوان/توضیح صفحه‌ی اصلی و عنوان/توضیح هر آدرس سایت.
 * افزونه اگر Yoast / Rank Math / SEOPress باشد در فیلدهای همان می‌نویسد، وگرنه خودش خروجی می‌دهد.
 * هر تغییر مقدار قبلی را برمی‌گرداند تا قابل برگرداندن باشد.
 */
class SiteSeoService
{
    public const MIN_PLUGIN_VERSION = '1.10.0';

    /** نوشتن alt تصاویر در کتابخانه‌ی رسانه (برگه، محصول، قالب) از این نسخه. */
    public const MEDIA_MIN_VERSION = '1.12.1';

    /** پاک کردن کش صفحه (LiteSpeed، WP Rocket، …) بعد از هر تغییر؛ بدون آن رفع‌ها روی سایت دیده نمی‌شوند. */
    public const LATEST_VERSION = '1.12.5';

    protected const PATH = '/index.php?rest_route=/sevof-connector/v1/site-seo';

    protected const SIGNING_PATH = 'sevof-connector/v1/site-seo';

    public function __construct(protected ArticlePublishService $publisher) {}

    /** اتصال وردپرس با افزونه‌ای که این قابلیت را دارد. */
    public function connection(Site $site): ?SiteConnection
    {
        $connection = $site->connection;

        return $connection && $connection->isConnected() && $connection->wp_url && $this->supports($connection) ? $connection : null;
    }

    public function supports(SiteConnection $connection, string $minVersion = self::MIN_PLUGIN_VERSION): bool
    {
        return version_compare((string) $connection->plugin_version, $minVersion, '>=');
    }

    public function supportsMedia(Site $site): bool
    {
        $connection = $this->connection($site);

        return $connection !== null && $this->supports($connection, self::MEDIA_MIN_VERSION);
    }

    /** آیا سایت وردپرسی متصل است ولی افزونه‌اش برای این قابلیت قدیمی است. */
    public function outdated(Site $site, string $minVersion = self::MIN_PLUGIN_VERSION): bool
    {
        $connection = $site->connection;

        return $connection && $connection->isConnected() && ! $this->supports($connection, $minVersion);
    }

    public function status(SiteConnection $connection): array
    {
        return $this->request($connection, 'GET', self::PATH, self::SIGNING_PATH);
    }

    /** @param  array<string, mixed>  $values  search_visible, tagline, blogname, home_title, home_description, site_name, alternate_name, essentials */
    public function update(SiteConnection $connection, array $values): array
    {
        return $this->request($connection, 'PUT', self::PATH, self::SIGNING_PATH, $values);
    }

    public function meta(SiteConnection $connection, string $url): array
    {
        return $this->request($connection, 'GET', self::PATH.'/meta&url='.rawurlencode($url), self::SIGNING_PATH.'/meta');
    }

    /** @param  array{meta_title?: string, meta_description?: string}  $values */
    public function putMeta(SiteConnection $connection, string $url, array $values): array
    {
        return $this->request($connection, 'PUT', self::PATH.'/meta', self::SIGNING_PATH.'/meta', ['url' => $url] + $values);
    }

    /**
     * alt تصاویر در کتابخانه‌ی رسانه‌ی وردپرس (با آدرس تصویر، حتی نسخه‌ی کوچک‌شده‌ی ‎-300x200).
     * فقط alt خالی پر می‌شود، مگر force (برای برگرداندن). خروجی results: [{url, id, previous, applied}].
     *
     * @param  list<array{url: string, alt: string}>  $alts
     */
    public function putImageAlts(SiteConnection $connection, array $alts, bool $force = false): array
    {
        return $this->request($connection, 'PUT', self::PATH.'/image-alts', self::SIGNING_PATH.'/image-alts', ['alts' => array_values($alts), 'force' => $force]);
    }

    protected function request(SiteConnection $connection, string $method, string $path, string $signingPath, array $payload = []): array
    {
        // امضای افزونه فقط زمان (به ثانیه)، مسیر بدون query و بدنه را می‌پوشاند؛ دو GET بی‌بدنه در یک ثانیه
        // (مثلاً خواندن دو آدرس مختلف) امضای یکسان می‌گیرند و افزونه دومی را «تکراری» (409) رد می‌کند.
        // پس درخواست‌های این سرویس هر کدام در ثانیه‌ی جدا فرستاده می‌شوند و خواندنِ ردشده یک بار دوباره امتحان می‌شود.
        $this->waitForNextSecond($connection);
        $result = $this->publisher->signedRequest($connection, $method, $path, $payload, $signingPath);

        if ($method === 'GET' && ($result['body']['code'] ?? null) === 'sevof_replay_detected') {
            $this->waitForNextSecond($connection);
            $result = $this->publisher->signedRequest($connection, $method, $path, $payload, $signingPath);
        }

        if ($result['ok'] ?? false) {
            return (array) ($result['body'] ?? []);
        }

        $code = (string) ($result['body']['code'] ?? '');

        if ($code === 'sevof_unresolvable') {
            throw new SeoFixSkippedException('این آدرس برگه، نوشته یا محصول نیست (مثلاً بایگانی نویسنده یا تاریخ)؛ عنوانش از تنظیمات افزونه‌ی سئو یا قالب می‌آید.');
        }

        // محدودیت تعداد درخواست هاست، فایروال یا قطعی واسط: گذراست و ایجنت صبر می‌کند
        if (SiteUnreachableException::matches($result)) {
            throw new SiteUnreachableException('ارتباط با سایت ناموفق بود: '.Str::limit((string) ($result['message'] ?? 'خطای نامشخص'), 300));
        }

        throw new RuntimeException(match (true) {
            $code === 'sevof_unauthorized' => 'کلید اتصال افزونه‌ی یوتیکس روی سایت با پنل یکی نیست (افزونه دوباره نصب یا کلیدش عوض شده)؛ از بخش اتوماسیون افزونه را دوباره وصل کنید.',
            $code === 'rest_no_route' => 'افزونه‌ی یوتیکس روی سایت قدیمی است؛ نسخه‌ی '.self::MIN_PLUGIN_VERSION.' یا بالاتر را نصب کنید.',
            $code === 'sevof_replay_detected' => 'سایت این درخواست را تکراری تشخیص داد؛ چند ثانیه بعد دوباره امتحان کنید.',
            $code === 'sevof_seo_plugin_unsupported' => 'افزونه‌ی All in One SEO عنوان‌ها را در جدول‌های خودش نگه می‌دارد؛ از داخل همان افزونه اصلاح کنید.',
            default => 'ارتباط با سایت ناموفق بود: '.Str::limit((string) ($result['message'] ?? 'خطای نامشخص'), 300),
        });
    }

    /** آخرین ثانیه‌ای که برای هر اتصال درخواست فرستاده شد (در همین پردازش). */
    protected array $lastSecond = [];

    protected function waitForNextSecond(SiteConnection $connection): void
    {
        $last = $this->lastSecond[$connection->id] ?? 0;

        // بین همه‌ی workerها: هر ثانیه یک درخواست به هر سایت (insta-sale.ir: چند job هم‌زمان → 409 تکراری)
        for ($i = 0; $i < 100; $i++) {
            $now = time();
            if ($now > $last && Cache::add('site-seo-second:'.$connection->id.':'.$now, true, 5)) {
                break;
            }
            usleep(100_000);
        }

        $this->lastSecond[$connection->id] = time();
    }
}
