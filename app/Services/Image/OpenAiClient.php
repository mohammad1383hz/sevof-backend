<?php

namespace App\Services\Image;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * تولید تصویر مستقیم با API رسمی OpenAI (gpt-image-2).
 * هیچ‌وقت از پروکسی‌هایی مثل gapgpt.app/avalai.org رد نمی‌شود.
 */
class OpenAiClient
{
    protected const BASE_URL = 'https://api.openai.com/v1';

    public const MODEL = 'gpt-image-2';

    /**
     * Key from the `gapgpt` key pool: active rows whose base_url is api.openai.com itself (never a proxy).
     * Falls back to OPENAI_IMAGE_API_KEY when the pool has no usable key.
     */
    protected function apiKey(): string
    {
        // a key that just reported "no credit" is skipped; otherwise the random pick keeps landing on it
        $key = DB::table('gapgpt')
            ->where('status', 'active')
            ->where('base_url', 'like', '%api.openai.com%')
            ->pluck('api_key')
            ->map(fn ($k) => trim((string) $k))
            ->filter(fn (string $k) => str_starts_with($k, 'sk-') && ! Cache::has(self::outOfCreditKey($k)))
            ->shuffle()
            ->first();

        if (! $key) {
            $fallback = trim((string) config('seobot.openai_image.api_key'));
            $key = str_starts_with($fallback, 'sk-') && ! Cache::has(self::outOfCreditKey($fallback)) ? $fallback : null;
        }

        if (! $key) {
            throw new RuntimeException('OpenAI: no active key with credit for the official OpenAI base_url (gapgpt table or OPENAI_IMAGE_API_KEY).');
        }

        return $key;
    }

    protected static function outOfCreditKey(string $key): string
    {
        return 'openai-key-out-of-credit:'.sha1($key);
    }

    /** A failed OpenAI call; a key out of credit is set aside for 30 minutes so the next attempt uses another key. */
    protected function failure(string $key, \Illuminate\Http\Client\Response $response, mixed $data): RuntimeException
    {
        $message = (string) ($data['error']['message'] ?? $response->body());
        $code = (string) ($data['error']['code'] ?? '');

        if (str_contains($message, 'no credits remaining') || $code === 'insufficient_quota' || str_contains($message, 'exceeded your current quota')) {
            Cache::put(self::outOfCreditKey($key), true, now()->addMinutes(30));
            Log::warning('OpenAI: key out of credit set aside', ['key' => substr($key, 0, 7).'…'.substr($key, -4)]);

            // no "quota" in the message, so isRetryableError retries (with another key)
            return new RuntimeException("OpenAI [http_status:{$response->status()}]: key out of credit, switching key");
        }

        return new RuntimeException("OpenAI [http_status:{$response->status()}]: {$message}");
    }

    // نسبت تصویر → سایز API (پیش‌فرض افقی برای تصاویر داخل متن).
    public const SIZES = ['1:1' => '1024x1024', '16:9' => '1280x720'];
    protected const QUALITY = 'low';

    // خروجی پیش‌فرض PNG (~۱.۵-۳MB) است؛ WebP با فشرده‌سازی ۸۰ حدود ۱۰ برابر سبک‌تر است.
    protected const OUTPUT_FORMAT = 'webp';
    protected const OUTPUT_COMPRESSION = 80;

public function generate(string $prompt, int $timeoutSeconds, string $aspectRatio = '16:9'): array
{
    $key = $this->apiKey();
    $response = Http::withToken($key)
        ->timeout(max(10, $timeoutSeconds))
        ->post(self::BASE_URL.'/images/generations', [
            'model' => self::MODEL,
            'prompt' => $prompt,
            'size' => self::SIZES[$aspectRatio] ?? self::SIZES['16:9'],
            'quality' => self::QUALITY,
            'output_format' => self::OUTPUT_FORMAT,
            'output_compression' => self::OUTPUT_COMPRESSION,
            'n' => 1,
        ]);

    $data = $response->json();

    Log::info('OpenAI image generation response', [
        'status' => $response->status(),
        'body' => $this->redactBase64($data),
    ]);

    if (! $response->successful()) {
        throw $this->failure($key, $response, $data);
    }

    $img = $data['data'][0] ?? null;
    $format = $data['output_format'] ?? self::OUTPUT_FORMAT;
    $url = $img['url'] ?? (isset($img['b64_json']) ? "data:image/{$format};base64,".$img['b64_json'] : null);

    if (! $url) {
        throw new RuntimeException('OpenAI: no image in the response.');
    }

    return ['url' => $url, 'usage' => $data['usage'] ?? null];
}

/**
 * مثل generate، ولی با عکس(های) مرجع: /images/edits تا شکل و رنگ محصول از عکس واقعی گرفته شود.
 *
 * @param  string[]  $referenceUrls
 */
public function edit(string $prompt, array $referenceUrls, int $timeoutSeconds, string $aspectRatio = '16:9'): array
{
    $key = $this->apiKey();
    $request = Http::withToken($key)->timeout(max(10, $timeoutSeconds));

    foreach (array_values($referenceUrls) as $i => $url) {
        $file = Http::timeout(20)->get($url);

        if (! $file->successful() || $file->body() === '') {
            throw new RuntimeException('OpenAI: could not download the product reference image: '.$url);
        }

        $type = strtok((string) $file->header('Content-Type'), ';') ?: 'image/jpeg';
        $request = $request->attach('image[]', $file->body(), "reference-{$i}.".(explode('/', $type)[1] ?? 'jpg'), ['Content-Type' => $type]);
    }

    $response = $request->post(self::BASE_URL.'/images/edits', [
        'model' => self::MODEL,
        'prompt' => $prompt,
        'size' => self::SIZES[$aspectRatio] ?? self::SIZES['16:9'],
        'quality' => self::QUALITY,
        'output_format' => self::OUTPUT_FORMAT,
        'output_compression' => self::OUTPUT_COMPRESSION,
        'n' => 1,
    ]);

    $data = $response->json();

    if (! $response->successful()) {
        throw $this->failure($key, $response, $data);
    }

    $img = $data['data'][0] ?? null;
    $format = $data['output_format'] ?? self::OUTPUT_FORMAT;
    $url = $img['url'] ?? (isset($img['b64_json']) ? "data:image/{$format};base64,".$img['b64_json'] : null);

    if (! $url) {
        throw new RuntimeException('OpenAI: no image in the response.');
    }

    return ['url' => $url, 'usage' => $data['usage'] ?? null];
}

/**
 * برای لاگ: b64_json (حجیم و باینری) رو حذف می‌کنه تا لاگ سنگین/بی‌فایده نشه.
 */
protected function redactBase64(?array $data): ?array
{
    if (! $data) {
        return $data;
    }

    if (isset($data['data']) && is_array($data['data'])) {
        foreach ($data['data'] as &$item) {
            if (isset($item['b64_json'])) {
                $item['b64_json'] = '[REDACTED base64, length='.strlen($item['b64_json']).']';
            }
        }
        unset($item);
    }

    return $data;
}
}
