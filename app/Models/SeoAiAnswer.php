<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** جواب ذخیره‌شده‌ی هوش مصنوعی دکتر سئو؛ کلید: «نوع|آدرس صفحه» یا «alt|فایل تصویر». */
class SeoAiAnswer extends Model
{
    protected $guarded = [];

    protected $casts = ['value' => 'array'];

    public static function recall(int $siteId, string $key): ?array
    {
        return static::where('site_id', $siteId)->where('key_hash', sha1($key))->first()?->value;
    }

    public static function remember(int $siteId, string $key, array $value): void
    {
        static::updateOrCreate(['site_id' => $siteId, 'key_hash' => sha1($key)], ['answer_key' => mb_substr($key, 0, 500), 'value' => $value]);
    }
}
