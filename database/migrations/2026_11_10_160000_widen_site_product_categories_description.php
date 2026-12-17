<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // توضیحات دسته با شورت‌کدهای page builder (مثل fusion_builder) از ۶۴KB ستون text بیشتر می‌شود
    public function up(): void
    {
        Schema::table('site_product_categories', function (Blueprint $table) {
            $table->longText('description')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('site_product_categories', function (Blueprint $table) {
            $table->text('description')->nullable()->change();
        });
    }
};
