<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\CustomerHealthReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** «سلامت مشتری و اثر واقعی سرویس»: بازگشت مشتری، تمدید، اثر فیچرها و نتیجه‌ی محتوا در گوگل. */
class AdminCustomerHealthController extends Controller
{
    public function index(Request $request, CustomerHealthReport $report)
    {
        if ($request->boolean('refresh')) {
            Cache::forget('admin.customer-health');
        }

        // محاسبه چند ثانیه طول می‌کشد و داده‌ی سرچ کنسول روزی یک بار عوض می‌شود
        $r = Cache::remember('admin.customer-health', now()->addMinutes(30), fn () => $report->build());

        return view('admin.customer-health.index', ['r' => $r]);
    }
}
