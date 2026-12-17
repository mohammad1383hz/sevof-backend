<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\SiteProduct;
use App\Services\Products\SiteProductService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * مسیر: app/Console/Commands/UpgradeCrawledProducts.php
 *
 * php artisan products:upgrade-crawled omdekoler.ir --dry-run
 * php artisan products:upgrade-crawled omdekoler.ir
 * php artisan products:upgrade-crawled omdekoler.ir --protect
 * php artisan products:upgrade-crawled omdekoler.ir --delete-clashes --dry-run
 * php artisan products:upgrade-crawled omdekoler.ir --delete-clashes
 */
class UpgradeCrawledProducts extends Command
{
    protected $signature = 'products:upgrade-crawled {domain}
        {--dry-run : فقط گزارش بده، چیزی تغییر نکند}
        {--protect : ردیف‌های ارتقایافته is_manual شوند تا sync آن‌ها را به‌خاطر «خارج از ۱۰۰ اخیر» پاک نکند}
        {--delete-clashes : ردیف‌های crawled تکراری (که ردیف woocommerce هم‌slug دارند) حذف شوند و ردیف woocommerce بماند}';

    protected $description = 'محصولات crawled یک سایت ووکامرسی را بدون حذف، درجا به woocommerce (با external_id واقعی) تبدیل می‌کند';

    public function handle(SiteProductService $service): int
    {
        $domain = preg_replace('#^https?://|/.*$#i', '', (string) $this->argument('domain'));
        $site = Site::where('url', 'like', '%'.$domain.'%')->first();

        if (! $site) {
            $this->error('سایت در دیتابیس پیدا نشد.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');

        $this->info(sprintf('site #%d (%s)%s', $site->id, $site->url, $dry ? ' [dry-run]' : ''));

        try {
            $r = $service->upgradeCrawledToWoocommerce($site, (bool) $this->option('protect'), $dry);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['مورد', 'تعداد'], [
            ['کل ردیف‌های crawled', $r['total']],
            [$dry ? 'قابل ارتقا' : 'ارتقا یافت', $r['upgraded']],
            ['ناموجود (دست نخورد؛ sync حذفشان می‌کند)', $r['outofstock']],
            ['تداخل slug (ردیف woocommerce دیگری هست)', count($r['clash'])],
            ['پیدا نشد در Store API', count($r['unmatched'])],
        ]);

        $this->line('لیست کامل محصولات Store API گرفته شد: '.($r['complete'] ? 'بله' : 'خیر (ناقص)'));

        foreach (array_slice($r['clash'], 0, 10) as $c) {
            $this->warn(sprintf('  تداخل: ردیف #%d ← slug "%s" قبلاً مال ردیف #%d است', $c['id'], $c['slug'], $c['existing_id']));
        }

        foreach (array_slice($r['unmatched'], 0, 10) as $u) {
            $this->warn(sprintf('  پیدا نشد: #%d %s', $u['id'], $u['url']));
        }

        if ($this->option('delete-clashes')) {
            return $this->deleteClashes($site, $r['clash'], $dry);
        }

        return self::SUCCESS;
    }

    /**
     * ردیف‌های crawled تکراری را حذف می‌کند و ردیف woocommerce را نگه می‌دارد.
     * قبل از حذف، دوباره چک می‌کند که ردیف woocommerce هم‌slug واقعاً وجود دارد
     * (source=woocommerce و external_id پر) و ردیف حذف‌شونده هنوز crawled است.
     * توجه: جدول deleted_at ندارد، پس حذف کامل است.
     */
    private function deleteClashes(Site $site, array $clashes, bool $dry): int
    {
        $this->newLine();

        if (! $clashes) {
            $this->info('تداخلی برای حذف وجود ندارد.');

            return self::SUCCESS;
        }

        $validExisting = array_flip(
            SiteProduct::where('site_id', $site->id)
                ->where('source', 'woocommerce')
                ->whereNotNull('external_id')
                ->whereIn('id', array_map(fn ($c) => (int) $c['existing_id'], $clashes))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
        );

        $ids = [];
        $skipped = 0;

        foreach ($clashes as $c) {
            if (isset($validExisting[(int) $c['existing_id']])) {
                $ids[] = (int) $c['id'];
            } else {
                $skipped++;
            }
        }

        $this->line(sprintf('قابل حذف (crawled تکراری): %d | رد شد چون ردیف woocommerce معتبر پیدا نشد: %d', count($ids), $skipped));

        if ($dry) {
            $this->warn('dry-run بود؛ چیزی حذف نشد.');

            return self::SUCCESS;
        }

        if (! $ids) {
            return self::SUCCESS;
        }

        $deleted = 0;

        try {
            DB::transaction(function () use ($site, $ids, &$deleted) {
                foreach (array_chunk($ids, 200) as $chunk) {
                    $deleted += SiteProduct::where('site_id', $site->id)
                        ->where('source', 'crawled') // اطمینان نهایی: فقط crawled
                        ->whereIn('id', $chunk)
                        ->delete();
                }
            });
        } catch (\Throwable $e) {
            $this->error('خطا، هیچ ردیفی حذف نشد: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('ردیف crawled تکراری حذف شد: '.$deleted);

        return self::SUCCESS;
    }
}
