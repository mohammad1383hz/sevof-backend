<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // «سئو دکتر»: هر اسکن کامل سایت
        Schema::create('seo_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('queued')->index(); // queued | crawling | analyzing | done | failed
            $table->string('start_url', 2048);
            $table->unsignedInteger('max_pages');
            $table->unsignedInteger('pages_crawled')->default(0);
            $table->unsignedTinyInteger('score')->nullable();
            $table->json('site_checks')->nullable(); // robots، سایت‌مپ، https، www، 404 سفارشی
            $table->json('summary')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        // صفحه‌های پیداشده؛ ردیف بدون fetched_at همان صف کراول است
        Schema::create('seo_audit_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seo_audit_id')->constrained()->cascadeOnDelete();
            $table->string('url', 2048);
            $table->char('url_hash', 40);
            $table->unsignedSmallInteger('depth')->nullable(); // null = فقط از سایت‌مپ پیدا شد
            $table->boolean('in_sitemap')->default(false);
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('final_url', 2048)->nullable();
            $table->json('redirects')->nullable();
            $table->string('content_type', 120)->nullable();
            $table->unsignedInteger('load_ms')->nullable();
            $table->unsignedInteger('size_bytes')->nullable();
            $table->string('title', 1000)->nullable();
            $table->unsignedInteger('inlinks')->default(0);
            $table->json('data')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamps();

            $table->unique(['seo_audit_id', 'url_hash']);
            $table->index(['seo_audit_id', 'fetched_at']);
        });

        Schema::create('seo_audit_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seo_audit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seo_audit_page_id')->nullable()->constrained()->cascadeOnDelete(); // null = ایراد کل سایت
            $table->string('code', 60);
            $table->string('category', 20);
            $table->string('severity', 10);
            $table->json('details')->nullable();
            // رفع: null | generating | ready | applying | applied | failed | reverted
            $table->string('fix_status', 20)->nullable();
            $table->json('fix')->nullable();
            $table->text('fix_error')->nullable();
            $table->timestamp('fixed_at')->nullable();
            $table->timestamps();

            $table->index(['seo_audit_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_audit_issues');
        Schema::dropIfExists('seo_audit_pages');
        Schema::dropIfExists('seo_audits');
    }
};
