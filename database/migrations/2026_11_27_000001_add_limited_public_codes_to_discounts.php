<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discounts', function (Blueprint $table) {
            // null = any period; e.g. 6 means 6-month purchases only
            $table->unsignedTinyInteger('period_months')->nullable()->after('percentage');
            // null = unlimited; capped codes only apply when typed (never an automatic global discount)
            $table->unsignedInteger('max_uses')->nullable()->after('period_months');
            $table->unsignedInteger('used_count')->default(0)->after('max_uses');
        });
    }

    public function down(): void
    {
        Schema::table('discounts', function (Blueprint $table) {
            $table->dropColumn(['period_months', 'max_uses', 'used_count']);
        });
    }
};
