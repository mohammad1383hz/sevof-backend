<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // دسته‌بندی/برند/برچسب سایت، همان‌طور که افزونه‌ی یوتیکس گزارش می‌کند (با عنوان و متای سئوی فعلی).
        // جدا از site_product_categories است: آن جدول فقط برای وصل‌کردن محصول به دسته است و از Store API پر می‌شود.
        Schema::create('site_taxonomy_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained('sites')->cascadeOnDelete();
            $table->string('taxonomy', 50);                 // product_cat | product_brand | product_tag | category | post_tag
            $table->unsignedBigInteger('external_id');      // term_id وردپرس
            $table->unsignedBigInteger('parent_external_id')->nullable();
            $table->string('name');
            $table->string('slug', 191);
            $table->string('url', 500)->nullable();
            $table->unsignedInteger('items_count')->default(0);
            $table->longText('description')->nullable();
            $table->string('meta_title', 500)->nullable();
            $table->string('meta_description', 1000)->nullable();
            $table->string('focus_keyword', 191)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['site_id', 'taxonomy', 'external_id']);
            $table->index(['site_id', 'taxonomy']);
        });

        Schema::create('taxonomy_seo_optimizations', function (Blueprint $table) {
            $table->id();
            $table->ulid('token')->unique();
            $table->foreignId('site_id')->constrained('sites')->cascadeOnDelete();
            $table->foreignId('site_taxonomy_term_id')->constrained('site_taxonomy_terms')->cascadeOnDelete();
            $table->unsignedInteger('batch')->default(1)->index();
            $table->string('status', 20)->default('pending')->index();
            $table->json('missing_fields')->nullable();
            $table->json('queries')->nullable();            // کوئری‌های سرچ کنسولِ انتخاب‌شده برای همین دسته
            $table->json('result')->nullable();
            $table->json('approved_fields')->nullable();
            $table->text('custom_prompt')->nullable();
            $table->text('error')->nullable();

            $table->string('wp_sync_status', 20)->default('not_synced');
            $table->text('publish_error')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index(['site_id', 'site_taxonomy_term_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taxonomy_seo_optimizations');
        Schema::dropIfExists('site_taxonomy_terms');
    }
};
