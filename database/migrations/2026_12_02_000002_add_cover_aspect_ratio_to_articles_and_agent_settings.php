<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** نسبت تصویر شاخص (کاور): «1:1» مربعی (پیش‌فرض) یا «16:9» افقی — به‌صورت سایز API فرستاده می‌شود، نه داخل prompt. */
return new class extends Migration
{
    private const TABLES = ['articles', 'agent_settings'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'cover_aspect_ratio')) {
                Schema::table($name, fn (Blueprint $table) => $table->string('cover_aspect_ratio', 5)->default('1:1'));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('cover_aspect_ratio'));
        }
    }
};
