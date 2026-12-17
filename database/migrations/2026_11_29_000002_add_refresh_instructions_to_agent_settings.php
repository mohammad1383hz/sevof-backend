<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** دستورالعمل اختصاصی صاحب سایت برای «آپدیت مقاله‌ها» و نمایش تاریخ به‌روزرسانی در متن پست. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            $table->text('refresh_instructions')->nullable();
            $table->boolean('refresh_show_updated_date')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            $table->dropColumn(['refresh_instructions', 'refresh_show_updated_date']);
        });
    }
};
