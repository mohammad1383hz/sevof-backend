<?php

namespace Tests\Unit;

use App\Http\Resources\PlanResource;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Http\Request;
use Tests\TestCase;

class PlanBillingPeriodTest extends TestCase
{
    /** Sevof Pro: $45 a month, 3,000 credits, 30 articles; 6 months −20%, 12 months −40%. */
    private function proPlan(): Plan
    {
        return (new Plan)->forceFill([
            'price' => 4500,
            'credit' => 3000,
            'article_limit' => 30,
            'is_free' => false,
            'discount_percentage' => 0,
            'quarterly_discount_percentage' => 0,
            'semiannual_discount_percentage' => 20,
            'annual_discount_percentage' => 40,
        ]);
    }

    public function test_period_prices_use_their_own_discount(): void
    {
        $plan = $this->proPlan();

        $this->assertSame(4500, $plan->final_price);
        $this->assertSame(4500, $plan->priceFor(1));
        $this->assertSame(27_000, $plan->originalPriceFor(6));
        $this->assertSame(21_600, $plan->priceFor(6));
        $this->assertSame(54_000, $plan->originalPriceFor(12));
        $this->assertSame(32_400, $plan->priceFor(12));
        $this->assertSame(18_000.0, $plan->creditFor(6));
        $this->assertSame(36_000.0, $plan->creditFor(12));
    }

    public function test_free_plan_is_monthly_only(): void
    {
        $service = new SubscriptionService;
        $free = (new Plan)->forceFill(['price' => 0, 'credit' => 36, 'is_free' => true]);

        $this->assertSame([1], $free->availablePeriods());
        $this->assertSame(1, $service->normalizePeriod($free, 6));
        $this->assertSame(6, $service->normalizePeriod($this->proPlan(), 6));
        $this->assertSame(12, $service->normalizePeriod($this->proPlan(), 12));
        $this->assertSame(1, $service->normalizePeriod($this->proPlan(), 3));
        $this->assertSame(1, $service->normalizePeriod($this->proPlan(), 2));
    }

    public function test_yearly_period_lasts_a_calendar_year(): void
    {
        $service = new SubscriptionService;
        $days = fn (int $months) => (fn () => $this->periodDays((new Plan)->forceFill(['is_free' => false]), $months))->call($service);

        $this->assertSame(30, $days(1));
        $this->assertSame(180, $days(6));
        $this->assertSame(365, $days(12));
    }

    public function test_subscription_credit_limit_falls_back_to_plan_credit(): void
    {
        $legacy = (new Subscription)->forceFill(['credit_used' => 100])->setRelation('plan', $this->proPlan());
        $yearly = (new Subscription)->forceFill(['credit_used' => 1000, 'credit_limit' => 36_000])->setRelation('plan', $this->proPlan());

        $this->assertSame(2900.0, $legacy->remainingCredit());
        $this->assertSame(35_000.0, $yearly->remainingCredit());
    }

    public function test_resource_exposes_all_periods(): void
    {
        $periods = (new PlanResource($this->proPlan()))->toArray(new Request)['periods'];

        $this->assertSame([1, 6, 12], array_column($periods, 'months'));
        $this->assertSame(3600, $periods[1]['monthly_price']);
        $this->assertSame(20, $periods[1]['discount_percentage']);
        $this->assertSame(2700, $periods[2]['monthly_price']);
        $this->assertSame(40, $periods[2]['discount_percentage']);
        $this->assertEquals(36_000, $periods[2]['credit']);
    }
}
