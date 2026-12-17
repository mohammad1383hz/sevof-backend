<?php

namespace App\Console\Commands;

use App\Models\SeoAuditIssue;
use App\Models\Site;
use App\Models\Subscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * برگرداندن کریدیت هوش مصنوعیِ دکتر سئو برای تغییرهایی که روی سایت اعمال نشدند.
 * پیش‌فرض فقط حساب می‌کند؛ با --apply برمی‌گرداند. هر ردیف علامت refunded_at می‌خورد و دوبار برنمی‌گردد.
 */
class RefundSeoAuditCredit extends Command
{
    protected $signature = 'seo-audit:refund
                            {domain : دامنه‌ی سایت، مثلاً nbky.ir}
                            {--days=3 : کریدیت چند روز اخیر}
                            {--with-advice : راهنماهای هوش مصنوعی هم برگردد}
                            {--apply : واقعاً برگرداند (بدون آن فقط گزارش)}';

    protected $description = 'کریدیت رفع‌های دکتر سئو که روی سایت اعمال نشدند را به اشتراک کاربر برمی‌گرداند';

    protected const SERVICES = ['ai.seo_audit_image_alts', 'ai.seo_audit_meta_title', 'ai.seo_audit_meta_description', 'ai.seo_audit_site_identity'];

    public function handle(): int
    {
        $site = Site::where('domain', $this->argument('domain'))->first();
        if (! $site) {
            $this->error('سایتی با این دامنه پیدا نشد.');

            return self::FAILURE;
        }

        $rows = DB::table('token_usage_records')
            ->where('user_id', $site->user_id)
            ->whereIn('service_name', [...self::SERVICES, ...($this->option('with-advice') ? ['ai.seo_audit_advice'] : [])])
            ->where('created_at', '>', now()->subDays(max(1, (int) $this->option('days'))))
            ->get(['id', 'subscription_id', 'service_name', 'credit', 'total_tokens', 'metadata']);

        $meta = fn ($row) => json_decode((string) ($row->metadata ?? ''), true) ?: [];
        $issueIds = $rows->map(fn ($row) => $meta($row)['seo_audit_issue_id'] ?? null)->filter()->unique();
        $applied = SeoAuditIssue::whereIn('id', $issueIds)->where('fix_status', SeoAuditIssue::FIX_APPLIED)->pluck('id')->flip();

        // هنوز برنگشته و ایرادش روی سایت اعمال نشد (یا ایرادش با اسکن قدیمی پاک شده)؛ راهنما اگر خواسته شد همیشه
        $refund = $rows->filter(fn ($row) => empty($meta($row)['refunded_at']) && $row->subscription_id
            && ($row->service_name === 'ai.seo_audit_advice' || ! isset($applied[$meta($row)['seo_audit_issue_id'] ?? 0])));

        foreach ($refund->groupBy('service_name') as $service => $group) {
            $this->line($service.': '.$group->count().' درخواست، '.round($group->sum('credit'), 2).' کریدیت');
        }
        $this->info('جمع: '.$refund->count().' درخواست، '.round($refund->sum('credit'), 2).' کریدیت'.($this->option('apply') ? '' : ' (فقط گزارش؛ برای برگرداندن --apply)'));

        if (! $this->option('apply') || $refund->isEmpty()) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($refund, $meta) {
            foreach ($refund->groupBy('subscription_id') as $subscriptionId => $group) {
                $subscription = Subscription::lockForUpdate()->findOrFail($subscriptionId);
                $credit = round((float) $group->sum('credit'), 4);
                $subscription->forceFill([
                    'credit_used' => max(0, (float) $subscription->credit_used - $credit),
                    'tokens_used' => max(0, (int) $subscription->tokens_used - (int) $group->sum('total_tokens')),
                ])->save();

                foreach ($group as $row) {
                    DB::table('token_usage_records')->where('id', $row->id)->update(['metadata' => json_encode(
                        $meta($row) + ['refunded_at' => now()->toIso8601String(), 'refunded_to_subscription' => (int) $subscriptionId],
                        JSON_UNESCAPED_UNICODE,
                    )]);
                }

                $this->info("اشتراک {$subscriptionId}: {$credit} کریدیت برگشت؛ مصرف‌شده‌ی فعلی ".round((float) $subscription->credit_used, 2));
            }
        });

        return self::SUCCESS;
    }
}
