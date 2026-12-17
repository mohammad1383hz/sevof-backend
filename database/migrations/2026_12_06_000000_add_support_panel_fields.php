<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // نقش «support» = کارشناس پشتیبانی که فقط به پنل /ticket دسترسی دارد
        Schema::table('admins', function (Blueprint $table) {
            $table->string('role', 32)->default('viewer')->change();
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->timestamp('referred_at')->nullable()->index();
            $table->foreignId('referred_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->text('referral_note')->nullable();
            $table->timestamp('referral_resolved_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('admins')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('referred_by');
            $table->dropConstrainedForeignId('closed_by');
            $table->dropIndex(['referred_at']);
            $table->dropColumn(['referred_at', 'referral_note', 'referral_resolved_at']);
        });
    }
};
