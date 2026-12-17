<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * کلیک و نمایش روزانه‌ی کل هر سایت از سرچ کنسول (تا ۱۶ ماه گذشته)، برای سنجش رشد واقعی قبل و بعد از یوتیکس.
 * جدول‌های metrics فقط ۲۸ روز اخیر و قبلش را نگه می‌دارند و هر روز پاک و پر می‌شوند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_console_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('clicks');
            $table->unsignedInteger('impressions');
            $table->decimal('position', 6, 2)->nullable();
            $table->unique(['site_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_console_daily');
    }
};
