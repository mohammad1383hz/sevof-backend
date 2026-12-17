<?php

namespace App\Console\Commands;

use App\Services\SeoAudit\SeoExampleLeakCleaner;
use Illuminate\Console\Command;

/** عنوان/توضیح‌هایی که سئو دکتر با مثال پرامپت قدیمی («۶۰ تن»، «PC220-7») نوشت، از روی سایت‌ها پاک می‌شوند. */
class CleanSeoExampleLeak extends Command
{
    protected $signature = 'seo-doctor:clean-example-leak {--apply : روی سایت‌ها بنویس (بدون آن فقط گزارش)} {--site= : فقط همین site_id}';

    protected $description = 'پاک کردن «۶۰ تن» و «PC220-7» که سئو دکتر از مثال پرامپت به عنوان‌ها و توضیح‌ها چسباند';

    public function handle(SeoExampleLeakCleaner $cleaner): int
    {
        $rows = $cleaner->run((bool) $this->option('apply'), $this->option('site') ? (int) $this->option('site') : null);

        foreach ($rows->countBy('status') as $status => $count) {
            $this->line("{$status}: {$count}");
        }

        return self::SUCCESS;
    }
}
