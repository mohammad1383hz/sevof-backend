<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * بردار معنایی هر عنوان فقط یک بار ساخته می‌شود و برای همه‌ی سایت‌ها و همه‌ی دفعه‌های بعد همین‌جا می‌ماند.
     * hash = sha1(مدل|ابعاد|متن)؛ vector = float32 بسته‌بندی‌شده با base64.
     */
    public function up(): void
    {
        Schema::create('title_embeddings', function (Blueprint $table) {
            $table->id();
            $table->char('hash', 40)->unique();
            $table->text('vector');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('title_embeddings');
    }
};
