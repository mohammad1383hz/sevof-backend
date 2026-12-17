<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entity_keywords', function (Blueprint $table) {
            // کلمه‌ای که صاحب سایت دستی (از افزونه) اضافه کرده؛ Agent برای هرکدام حداقل یک مقاله می‌نویسد
            $table->boolean('is_manual')->default(false)->after('source_variants');
            $table->timestamp('used_at')->nullable()->after('is_manual');
            $table->index(['site_id', 'is_manual']);
        });
    }

    public function down(): void
    {
        Schema::table('entity_keywords', function (Blueprint $table) {
            $table->dropIndex(['site_id', 'is_manual']);
            $table->dropColumn(['is_manual', 'used_at']);
        });
    }
};
