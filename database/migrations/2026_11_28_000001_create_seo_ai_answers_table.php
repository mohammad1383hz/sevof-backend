<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * حافظه‌ی دائمی جواب‌های هوش مصنوعیِ دکتر سئو برای هر سایت (عنوان/توضیح هر صفحه، alt هر تصویر، راهنما، هویت سایت).
 * مستقل از اسکن‌ها (اسکن‌های قدیمی پاک می‌شوند): همان ایراد در اسکن بعدی بدون هوش مصنوعی و بدون کریدیت همان جواب را می‌گیرد.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_ai_answers')) {
            return;
        }

        Schema::create('seo_ai_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->index();
            $table->char('key_hash', 40);
            $table->string('answer_key', 500);
            $table->json('value');
            $table->timestamps();
            $table->unique(['site_id', 'key_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_ai_answers');
    }
};
