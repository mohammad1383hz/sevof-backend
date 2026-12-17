<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The old default gpt-5-nano is Sevof Mini, so paid plans' automations wrote with the weaker model.
    // Free plans always get the free model (ChatModelResolver::resolve), so nothing changes for them.
    public function up(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            $table->string('content_model')->default('sevof-2-pro')->change();
        });

        DB::table('agent_settings')->where('content_model', 'gpt-5-nano')->update(['content_model' => 'sevof-2-pro']);
    }

    public function down(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            $table->string('content_model')->default('gpt-5-nano')->change();
        });
    }
};
