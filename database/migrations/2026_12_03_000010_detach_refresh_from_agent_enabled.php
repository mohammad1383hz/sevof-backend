<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «ویرایش مقالات» دیگر به روشن بودن «تولید مقالات» وابسته نیست. سایت‌هایی که اتوماسیون را خاموش کرده بودند
 * تا امروز ویرایش خودکار هم نداشتند؛ همان‌طور خاموش می‌مانند تا بدون خبر کریدیتشان مصرف نشود.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('agent_settings')->where('refresh_enabled', true)->where('agent_enabled', false)->update(['refresh_enabled' => false]);
    }

    public function down(): void {}
};
