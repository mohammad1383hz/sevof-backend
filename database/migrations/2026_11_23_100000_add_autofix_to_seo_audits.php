<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // «رفع همه با یک کلیک»: وضعیت ایجنت، مراحل، گزارش زنده و اسکن تأیید بعد از رفع
        Schema::table('seo_audits', function (Blueprint $table) {
            $table->json('autofix')->nullable()->after('summary');
        });
    }

    public function down(): void
    {
        Schema::table('seo_audits', function (Blueprint $table) {
            $table->dropColumn('autofix');
        });
    }
};
