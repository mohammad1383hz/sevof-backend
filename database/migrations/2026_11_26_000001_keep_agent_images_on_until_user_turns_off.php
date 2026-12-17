<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * از ۲۶ سپتامبر دکمه‌ی خاموش‌کردن تصویر از پنل حذف بود و همه‌ی ایجنت‌ها عملاً تصویر می‌ساختند
 * (resolver حداقل ۱ تصویر می‌گذاشت). حالا خاموش واقعاً بی‌تصویر است، پس مقدار false قدیمی
 * روشن می‌شود تا رفتار فعلی هیچ کاربری بی‌خبر عوض نشود.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('agent_settings')->where('image_generation_enabled', false)->update(['image_generation_enabled' => true]);
    }

    public function down(): void
    {
    }
};
