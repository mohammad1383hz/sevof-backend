<?php

namespace App\Models;

use App\Models\Concerns\HasPublicToken;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Plan extends Model
{
    use HasPublicToken;
    use HasFactory;

    /** Purchasable periods in months: monthly, 6 months and yearly. */
    public const PERIODS = [1, 6, 12];

   protected $guarded = [
        'id',
    ];
    protected function casts(): array
    {
        return [
            'token_limit' => 'integer',
            'site_limit' => 'integer',
            'article_limit' => 'integer',
            'is_active' => 'boolean',
            'is_free' => 'boolean',
            'price' => 'integer',
            'quarterly_discount_percentage' => 'integer',
            'semiannual_discount_percentage' => 'integer',
            'annual_discount_percentage' => 'integer',
            'features' => 'array',
        ];
    }
public function getFinalPriceAttribute(): int
    {
        return $this->priceFor(1);
    }

    /** Periods this plan can be bought for; the free plan is monthly only. */
    public function availablePeriods(): array
    {
        return $this->is_free ? [1] : self::PERIODS;
    }

    public function discountPercentFor(int $months): int
    {
        $percent = self::activeCampaign() ? (config('seobot.campaign.discounts')[$this->slug][$months] ?? null) : null;
        $percent ??= match ($months) {
            3 => $this->quarterly_discount_percentage, // legacy 3-month purchases
            6 => $this->semiannual_discount_percentage,
            12 => $this->annual_discount_percentage,
            default => $this->discount_percentage,
        };

        return (int) min(100, max(0, (int) $percent));
    }

    /**
     * کمپین (بلک فرایدی) که همین الان فعال است، فقط برای بنر و شمارش معکوس؛ بیرون از بازه null.
     * درصدی اضافه نمی‌کند — تخفیف‌ها فقط از جدول plans می‌آیند.
     */
    public static function activeCampaign(): ?array
    {
        $c = config('seobot.campaign');
        if (empty($c['starts_at']) || empty($c['ends_at'])) {
            return null;
        }

        $tz = $c['timezone'] ?? 'UTC';
        $start = Carbon::parse($c['starts_at'], $tz);
        $end = ! empty($c['daily'])
            ? Carbon::now($tz)->startOfDay()->addDay() // midnight tonight in the sale timezone; moves a day forward by itself
            : Carbon::parse($c['ends_at'], $tz);
        $now = Carbon::now();
        if ($now->lt($start) || $now->gte($end)) {
            return null;
        }

        return [
            'title' => $c['title'] ?? '',
            'ends_at' => $end->toIso8601String(),
            'seconds_left' => (int) $now->diffInSeconds($end, true),
            'extended' => (bool) ($c['extended'] ?? false),
            'months' => array_values(array_map('intval', $c['months'] ?? [12, 6])), // periods the banner highlights
            'code' => once(fn () => self::campaignCode($c['code'] ?? null)),
        ];
    }

    /** کد عمومی کمپین اگر هنوز قابل استفاده است: کد، درصد و مدت‌هایی که رویشان اعمال می‌شود. */
    private static function campaignCode(?string $code): ?array
    {
        $discount = $code ? Discount::global()->byCode($code)->first() : null;
        if (! $discount?->isUsable()) {
            return null;
        }

        return [
            'code' => $discount->code,
            'percent' => (int) $discount->percentage,
            'months' => array_values(array_filter(self::PERIODS, fn (int $m) => $m >= (int) ($discount->period_months ?? 1))),
        ];
    }

    /** Full-period price before the period discount (integer cents). */
    public function originalPriceFor(int $months): int
    {
        return (int) $this->price * $months;
    }

    /** Final full-period price after that period's discount (integer cents). */
    public function priceFor(int $months): int
    {
        $original = $this->originalPriceFor($months);

        return (int) max(0, round($original - $original * $this->discountPercentFor($months) / 100));
    }

    /** Credit for the whole period: the plan's monthly credit × months. */
    public function creditFor(int $months): float
    {
        return (float) $this->credit * $months;
    }
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeFree($query)
    {
        return $query->where('is_free', true);
    }

    public static function findBySlug(string $slug): ?self
    {
        return static::where('slug', $slug)->first();
    }
}
