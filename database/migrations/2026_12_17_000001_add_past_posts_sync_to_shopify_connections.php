<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Shopify stores sync their past blog articles like WordPress sites do (PastPostsService). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('shopify_connections', 'past_posts_sync_status')) {
            return;
        }

        Schema::table('shopify_connections', function (Blueprint $table) {
            $table->string('past_posts_sync_status', 20)->nullable();
            $table->timestamp('past_posts_synced_at')->nullable();
            $table->text('past_posts_sync_error')->nullable();
            $table->timestamp('past_posts_sync_started_at')->nullable();
            $table->unsignedInteger('past_posts_total')->nullable();
            $table->unsignedInteger('past_posts_fetched')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shopify_connections', function (Blueprint $table) {
            $table->dropColumn(['past_posts_sync_status', 'past_posts_synced_at', 'past_posts_sync_error', 'past_posts_sync_started_at', 'past_posts_total', 'past_posts_fetched']);
        });
    }
};
