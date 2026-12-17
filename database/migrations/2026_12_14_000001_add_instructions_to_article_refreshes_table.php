<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('article_refreshes', function (Blueprint $table) {
            // خواسته‌ی کاربر برای همین یک نوبت آپدیت (پرامپت دلخواه کنار دکمه‌ی به‌روزرسانی)
            $table->text('instructions')->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('article_refreshes', function (Blueprint $table) {
            $table->dropColumn('instructions');
        });
    }
};
