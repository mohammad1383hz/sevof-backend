<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopify_connections', function (Blueprint $table) {
            // Expiring offline tokens (1 hour) + rotating refresh token (90 days). Null = old permanent token.
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('refresh_token_expires_at')->nullable();

            // Switched from the app inside Shopify admin; see ShopifyConnection::autoPublishes().
            $table->boolean('auto_publish')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('shopify_connections', function (Blueprint $table) {
            $table->dropColumn(['refresh_token', 'token_expires_at', 'refresh_token_expires_at', 'auto_publish']);
        });
    }
};
