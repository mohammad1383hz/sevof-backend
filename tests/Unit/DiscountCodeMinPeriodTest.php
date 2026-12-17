<?php

namespace Tests\Unit;

use App\Models\Discount;
use App\Models\User;
use App\Services\DiscountService;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DiscountCodeMinPeriodTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            $this->markTestSkipped('needs sqlite :memory:');
        }

        Schema::create('discounts', function ($t) {
            $t->id();
            $t->string('code')->unique();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedTinyInteger('percentage');
            $t->unsignedTinyInteger('period_months')->nullable();
            $t->unsignedInteger('max_uses')->nullable();
            $t->unsignedInteger('used_count')->default(0);
            $t->unsignedInteger('duration_minutes')->nullable();
            $t->boolean('activate_on_login')->default(false);
            $t->timestamp('activated_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('payments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('discount_id')->nullable();
            $t->string('status');
            $t->timestamps();
        });
    }

    public function test_period_months_is_the_shortest_period_the_code_accepts(): void
    {
        Discount::create(['code' => 'YTX15', 'percentage' => 15, 'period_months' => 3, 'max_uses' => 100, 'activated_at' => now(), 'is_active' => true]);
        Discount::create(['code' => 'SALE6', 'percentage' => 10, 'period_months' => 6, 'max_uses' => 5, 'activated_at' => now(), 'is_active' => true]);
        $user = (new User)->forceFill(['id' => 1]);
        $find = fn (string $code, int $months) => app(DiscountService::class)->findUsableDiscountByCode($code, $user, $months)?->code;

        $this->assertNull($find('YTX15', 1));
        $this->assertSame('YTX15', $find('YTX15', 3));
        $this->assertSame('YTX15', $find('YTX15', 6));
        $this->assertNull($find('SALE6', 3));
        $this->assertSame('SALE6', $find('SALE6', 6));
    }
}
