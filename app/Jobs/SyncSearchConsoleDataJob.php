<?php

namespace App\Jobs;

use App\Models\SiteSearchConsoleProperty;
use App\Services\GoogleSearchConsoleService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

class SyncSearchConsoleDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    // ۶ درخواست پشت‌سرهم با timeout ۴۵ ثانیه؛ ۱۲۰ برای سایت بزرگ کم بود و job وسط کار کشته می‌شد
    public int $timeout = 360;

    public function __construct(public int $propertyId)
    {
    }

    public function handle(GoogleSearchConsoleService $service): void
    {
        $property = SiteSearchConsoleProperty::findOrFail($this->propertyId);
        $service->sync($property);
    }

    /** وقتی job کشته شود catch داخل sync اجرا نمی‌شود و وضعیت روی syncing می‌ماند؛ پنل تا ابد «در حال دریافت» نشان می‌داد */
    public function failed(?Throwable $exception): void
    {
        SiteSearchConsoleProperty::whereKey($this->propertyId)
            ->whereIn('sync_status', ['queued', 'syncing'])
            ->update([
                'sync_status' => 'failed',
                'last_sync_error' => Str::limit($exception?->getMessage() ?: 'دریافت داده بیش از حد طول کشید.', 2000),
            ]);
    }
}
