<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopify_connections', function (Blueprint $table) {
            // The merchant's own app from Shopify's Dev Dashboard. Null = connected through the former one-click Sevof app.
            $table->string('client_id', 100)->nullable();
            $table->text('client_secret')->nullable();   // encrypted cast
            $table->string('author_name', 100)->nullable(); // default byline; null = the store's name
            // When the current approval happened: a late "app uninstalled" webhook must not remove a newer one.
            $table->timestamp('installed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shopify_connections', function (Blueprint $table) {
            $table->dropColumn(['client_id', 'client_secret', 'author_name', 'installed_at']);
        });
    }
};
