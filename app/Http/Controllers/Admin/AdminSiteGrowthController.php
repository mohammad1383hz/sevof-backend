<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\SiteGrowthReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** رشد سایت‌های متصل به سرچ کنسول: «واقعیت» (همه‌ی سایت‌ها) و «نتایج برای تبلیغ» (رشدهای قابل نمایش، با خروجی). */
class AdminSiteGrowthController extends Controller
{
    public function index(Request $request, SiteGrowthReport $report)
    {
        $tab = $request->query('tab') === 'showcase' ? 'showcase' : 'reality';

        return view('admin.site-growth.index', ['r' => $this->report($request, $report), 'tab' => $tab]);
    }

    /** خروجی ویترین برای طراحی استوری: json با سری ماهانه، یا csv برای اکسل. */
    public function export(Request $request, SiteGrowthReport $report): StreamedResponse
    {
        $rows = collect($this->report($request, $report)['showcase'])->map(fn ($r) => [
            'domain' => $r['domain'],
            'niche' => $r['niche'],
            'joined_sevof' => $r['joined']->toDateString(),
            'basis' => $r['basis'] === 'since' ? 'since_sevof' : 'last_28_days',
            'clicks_before_28d' => $r[$r['basis']]['clicks_before'],
            'clicks_after_28d' => $r[$r['basis']]['clicks_after'],
            'clicks_change_pct' => $r[$r['basis']]['change'],
            'impressions_before_28d' => $r[$r['basis']]['impressions_before'],
            'impressions_after_28d' => $r[$r['basis']]['impressions_after'],
            'impressions_change_pct' => $r[$r['basis']]['impressions_change'],
            'position_before' => $r[$r['basis']]['position_before'],
            'position_after' => $r[$r['basis']]['position_after'],
            'sevof_articles' => $r['activity']['articles'],
            'sevof_article_updates' => $r['activity']['refreshes'],
            'sevof_product_seo' => $r['activity']['product_seo'],
            'monthly_clicks' => $r['monthly'],
        ])->values();

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF"); // اکسل فارسی را بدون BOM خراب نشان می‌دهد
                fputcsv($out, array_keys(array_diff_key($rows->first() ?? ['domain' => ''], ['monthly_clicks' => 1])));
                foreach ($rows as $row) {
                    fputcsv($out, array_values(array_diff_key($row, ['monthly_clicks' => 1])));
                }
                fclose($out);
            }, 'sevof-results-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->streamDownload(
            fn () => print(json_encode(['generated_at' => now()->toIso8601String(), 'results' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)),
            'sevof-results-'.now()->format('Y-m-d').'.json',
            ['Content-Type' => 'application/json; charset=UTF-8'],
        );
    }

    protected function report(Request $request, SiteGrowthReport $report): array
    {
        if ($request->boolean('refresh')) {
            Cache::forget('admin.site-growth');
        }

        return Cache::remember('admin.site-growth', now()->addMinutes(30), fn () => $report->build());
    }
}
