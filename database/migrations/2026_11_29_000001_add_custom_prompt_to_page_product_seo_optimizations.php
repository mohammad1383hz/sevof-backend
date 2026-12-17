<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_product_seo_optimizations', function (Blueprint $table) {
            // دستور اختیاری کاربر برای نوشتن توضیحات (فقط وقتی یک محصول تکی انتخاب شده)
            $table->text('custom_prompt')->nullable()->after('batch');
        });
    }

    public function down(): void
    {
        Schema::table('page_product_seo_optimizations', function (Blueprint $table) {
            $table->dropColumn('custom_prompt');
        });
    }
};
