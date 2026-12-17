<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «تأیید موضوع قبل از نوشتن»: ایده‌ی اتوماسیون تا تأیید صاحب سایت در صف نوشتن نمی‌رود. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('agent_settings', 'require_idea_approval')) {
            Schema::table('agent_settings', fn (Blueprint $table) => $table->boolean('require_idea_approval')->default(false));
        }

        if (! Schema::hasColumn('article_ideas', 'awaiting_approval')) {
            Schema::table('article_ideas', fn (Blueprint $table) => $table->boolean('awaiting_approval')->default(false));
        }
    }

    public function down(): void
    {
        Schema::table('agent_settings', fn (Blueprint $table) => $table->dropColumn('require_idea_approval'));
        Schema::table('article_ideas', fn (Blueprint $table) => $table->dropColumn('awaiting_approval'));
    }
};
