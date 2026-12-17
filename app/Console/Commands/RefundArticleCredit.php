<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\Models\Subscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * برگرداندن کریدیت مقاله‌هایی که به گردن یوتیکس بوده‌اند (تکراریِ پست خود سایت، موضوع بی‌ربط، شکست در تولید).
 * مصرف هر مقاله از بازه‌ی ساختش خوانده می‌شود (metadata مصرف، شماره‌ی مقاله را ندارد).
 * پیش‌فرض فقط گزارش می‌دهد؛ با --apply برمی‌گرداند و هر ردیف refunded_at می‌خورد تا دوبار برنگردد.
 */
class RefundArticleCredit extends Command
{
    protected $signature = 'articles:refund
                            {articles : شماره‌ی مقاله‌ها با کاما، مثلاً 27010,27111}
                            {--apply : واقعاً برگرداند (بدون آن فقط گزارش)}';

    protected $description = 'کریدیت مقاله‌های تولیدشده‌ی بی‌استفاده را به اشتراک کاربر برمی‌گرداند';

    public function handle(): int
    {
        $ids = collect(explode(',', (string) $this->argument('articles')))->map(fn ($id) => (int) trim($id))->filter()->all();
        $articles = Article::with('site')->whereIn('id', $ids)->orderBy('id')->get();

        if ($articles->isEmpty()) {
            $this->error('مقاله‌ای با این شماره‌ها پیدا نشد.');

            return self::FAILURE;
        }

        $rows = collect();

        foreach ($articles as $article) {
            $userId = $article->site?->user_id;

            if (! $userId) {
                $this->warn("مقاله {$article->id}: سایتش پیدا نشد، رد شد.");

                continue;
            }

            // بازه‌ی ساخت همین مقاله؛ ایده‌ها پیش از ساخت مقاله مصرف شده‌اند و عمداً حساب نمی‌شوند
            $found = DB::table('token_usage_records')
                ->where('user_id', $userId)
                ->whereBetween('created_at', [$article->created_at, $article->updated_at->copy()->addMinutes(5)])
                ->get(['id', 'subscription_id', 'credit', 'total_tokens', 'metadata'])
                ->filter(fn ($row) => $row->subscription_id && empty($this->meta($row)['refunded_at']));

            $this->line("مقاله {$article->id} ({$article->status}): ".$found->count().' درخواست، '
                .round($found->sum('credit'), 2).' کریدیت | '.$article->title);

            $rows = $rows->concat($found);
        }

        $this->info('جمع: '.$rows->count().' درخواست، '.round($rows->sum('credit'), 2).' کریدیت'
            .($this->option('apply') ? '' : ' (فقط گزارش؛ برای برگرداندن --apply)'));

        if (! $this->option('apply') || $rows->isEmpty()) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($rows) {
            foreach ($rows->groupBy('subscription_id') as $subscriptionId => $group) {
                $subscription = Subscription::lockForUpdate()->findOrFail($subscriptionId);
                $credit = round((float) $group->sum('credit'), 4);
                $subscription->forceFill([
                    'credit_used' => max(0, (float) $subscription->credit_used - $credit),
                    'tokens_used' => max(0, (int) $subscription->tokens_used - (int) $group->sum('total_tokens')),
                ])->save();

                foreach ($group as $row) {
                    DB::table('token_usage_records')->where('id', $row->id)->update(['metadata' => json_encode(
                        $this->meta($row) + ['refunded_at' => now()->toIso8601String(), 'refunded_to_subscription' => (int) $subscriptionId],
                        JSON_UNESCAPED_UNICODE,
                    )]);
                }

                $this->info("اشتراک {$subscriptionId}: {$credit} کریدیت برگشت؛ مصرف‌شده‌ی فعلی ".round((float) $subscription->credit_used, 2));
            }
        });

        return self::SUCCESS;
    }

    protected function meta(object $row): array
    {
        return json_decode((string) ($row->metadata ?? ''), true) ?: [];
    }
}
