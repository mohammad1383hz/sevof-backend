<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Sevof sells one paid plan, "Sevof Pro": one quality article published every day.
 *
 * Credit budget per article (TokenUsageService: 1 credit = $0.01 of AI cost × USD_MULTIPLIER × markup,
 * i.e. 360 credits per $1 of raw provider cost):
 *   - text pipeline (brief, outline, ~7 sections, taxonomy, meta) on the pro model: ~60–75 credits
 *   - cover + in-article images: ~15–20 credits
 *   → budgeted at 100 credits per article, 30 articles = 3,000 credits a month.
 *
 * Prices (integer cents; credits and articles scale with the months bought):
 *   - 1 month:   $45,                 3,000 credits,  30 articles
 *   - 6 months:  $270 − 20% = $216    ($36/month), 18,000 credits, 180 articles
 *   - 12 months: $540 − 40% = $324    ($27/month), 36,000 credits, 360 articles
 *
 * Other paid plans are deactivated, not deleted: their subscriptions and payments keep their plan_id.
 * The free plan (trial) is left as it is.
 */
return new class extends Migration
{
    private const SLUG = 'pro';

    private const PLAN = [
        'name' => 'Sevof Pro',
        'description' => 'One SEO article written, illustrated and published on your site every day.',
        'token_limit' => 0,
        'credit' => 3000,
        'site_limit' => 1,
        'article_limit' => 30,
        'is_active' => true,
        'is_free' => false,
        'price' => 4500,
        'discount_percentage' => 0,
        'quarterly_discount_percentage' => 0,
        'semiannual_discount_percentage' => 20,
        'annual_discount_percentage' => 40,
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('plans', 'annual_discount_percentage')) {
            Schema::table('plans', function (Blueprint $table) {
                $table->unsignedTinyInteger('annual_discount_percentage')->default(0)->after('semiannual_discount_percentage');
            });
        }

        $now = now();
        $existing = DB::table('plans')->where('slug', self::SLUG)->first();

        if ($existing) {
            DB::table('plans')->where('id', $existing->id)->update(self::PLAN + ['updated_at' => $now]);
        } else {
            DB::table('plans')->insert(self::PLAN + [
                'slug' => self::SLUG,
                'token' => strtolower((string) Str::ulid()),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('plans')
            ->where('is_free', false)
            ->where('slug', '!=', self::SLUG)
            ->update(['is_active' => false, 'updated_at' => $now]);
    }

    public function down(): void
    {
        // Plan rows are data: the Pro row stays and deactivated plans are not re-enabled automatically.
        if (Schema::hasColumn('plans', 'annual_discount_percentage')) {
            Schema::table('plans', function (Blueprint $table) {
                $table->dropColumn('annual_discount_percentage');
            });
        }
    }
};
