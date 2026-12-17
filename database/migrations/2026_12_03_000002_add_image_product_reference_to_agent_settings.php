<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** تصویر مقاله با عکس واقعی محصول هم‌نام در فروشگاه به‌عنوان مرجع ساخته شود (شکل شیشه/جعبه‌ی اصل). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('agent_settings', 'image_product_reference')) {
            return;
        }

        Schema::table('agent_settings', fn (Blueprint $table) => $table->boolean('image_product_reference')->default(false));
    }

    public function down(): void
    {
        Schema::table('agent_settings', fn (Blueprint $table) => $table->dropColumn('image_product_reference'));
    }
};
