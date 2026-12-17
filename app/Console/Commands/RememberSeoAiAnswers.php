<?php

namespace App\Console\Commands;

use App\Models\SeoAiAnswer;
use App\Models\SeoAudit;
use App\Models\SeoAuditIssue;
use App\Services\SeoAudit\IssueCatalog;
use App\Services\SeoAudit\SeoAuditFixService;
use Illuminate\Console\Command;

/**
 * یک بار بعد از ساخت جدول seo_ai_answers: جواب‌های هوش مصنوعی که از قبل در اسکن‌های موجود هست (پیشنهاد آماده، اعمال‌شده،
 * ناموفق و راهنما) به حافظه‌ی دائمی می‌روند تا اسکن بعدی آن‌ها را بدون کریدیت دوباره استفاده کند. دوباره اجرا کردنش بی‌خطر است.
 */
class RememberSeoAiAnswers extends Command
{
    protected $signature = 'seo-audit:remember-answers {--site= : فقط همین سایت}';

    protected $description = 'جواب‌های هوش مصنوعی دکتر سئو در اسکن‌های موجود را در حافظه‌ی دائمی هر سایت ذخیره می‌کند';

    public function handle(): int
    {
        $saved = 0;

        SeoAuditIssue::query()
            ->whereIn('seo_audit_id', SeoAudit::query()->when($this->option('site'), fn ($q, $site) => $q->where('site_id', $site))->select('id'))
            ->where(fn ($q) => $q->whereNotNull('fix')->orWhereNotNull('advice'))
            ->with(['page:id,url,final_url', 'audit:id,site_id'])
            ->orderBy('id') // جدیدترها آخر نوشته می‌شوند و می‌مانند
            ->chunkById(500, function ($issues) use (&$saved) {
                foreach ($issues as $issue) {
                    foreach ($this->answers($issue) as $key => $value) {
                        SeoAiAnswer::remember($issue->audit->site_id, $key, $value);
                        $saved++;
                    }
                }
            });

        $this->info("{$saved} جواب ذخیره شد.");

        return self::SUCCESS;
    }

    /** @return array<string, array> */
    protected function answers(SeoAuditIssue $issue): array
    {
        $answers = [];
        $proposal = (array) ($issue->fix['proposal'] ?? []);
        $type = IssueCatalog::fixType($issue->code);

        if (in_array($type, ['meta_title', 'meta_description'], true) && $issue->page && trim((string) ($proposal['value'] ?? '')) !== '') {
            $answers[SeoAuditFixService::metaKey($issue, $type)] = ['value' => (string) $proposal['value']];
        }
        if ($type === 'image_alt') {
            foreach ((array) ($proposal['alts'] ?? []) as $row) {
                if (! empty($row['key']) && trim((string) ($row['alt'] ?? '')) !== '') {
                    $answers['alt|'.$row['key']] = ['alt' => (string) $row['alt']];
                }
            }
        }
        if ($type === 'site_identity' && ! empty($proposal['values']['site_name'])) {
            $values = (array) $proposal['values'];
            $answers['site|identity'] = ['site_name' => $values['site_name'], 'alternate_name' => (string) ($values['alternate_name'] ?? ''), 'tagline' => (string) ($values['tagline'] ?? '')];
        }
        if (($issue->advice['status'] ?? null) === 'ready') {
            $answers[SeoAuditFixService::adviceKey($issue)] = $issue->advice;
        }

        return $answers;
    }
}
