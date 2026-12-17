<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // راهنمای هوش مصنوعی مخصوص همین ایراد و همین صفحه: {status, summary, impact, steps[], code, code_language, error}
        Schema::table('seo_audit_issues', function (Blueprint $table) {
            $table->json('advice')->nullable()->after('fix_error');
        });
    }

    public function down(): void
    {
        Schema::table('seo_audit_issues', function (Blueprint $table) {
            $table->dropColumn('advice');
        });
    }
};
