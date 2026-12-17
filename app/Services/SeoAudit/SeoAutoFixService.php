<?php

namespace App\Services\SeoAudit;

use App\Exceptions\InsufficientCreditException;
use App\Exceptions\SeoFixSkippedException;
use App\Exceptions\SiteUnreachableException;
use App\Jobs\SeoAutoFixJob;
use App\Models\SeoAudit;
use App\Models\SeoAuditIssue;
use App\Models\Site;
use App\Services\SubscriptionService;
use App\Services\TokenUsageService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * «رفع همه با یک کلیک»: ایجنتی که همه‌ی ایرادهای قابل‌رفع را به ترتیب اهمیت، یکی‌یکی می‌سازد و روی سایت
 * اعمال می‌کند، گزارش زنده می‌دهد و در پایان سایت را دوباره اسکن می‌کند تا نتیجه دیده شود.
 * هر تغییر نسخه‌ی قبلی را نگه می‌دارد و «برگرداندن همه» دارد.
 */
class SeoAutoFixService
{
    /** Work order: first the things without which the site is not visible on Google at all. */
    public const STEPS = [
        'site_visibility' => 'Open the site to Google',
        'seo_essentials' => 'Turn on Sevof SEO essentials',
        'site_identity' => 'Set the site name and tagline for Google',
        'meta_title' => 'Write SEO titles for pages',
        'meta_description' => 'Write meta descriptions for pages',
        'image_alt' => 'Write image alt text',
        'h1_demote' => 'Tidy up H1 headings',
        'arabic_chars' => 'Fix Arabic "ي/ك" letters',
        'image_dimensions' => 'Add dimensions to images',
    ];

    /** تخمین توکن هر رفع با هوش مصنوعی (ورودی، خروجی). */
    public const AI_TOKENS = ['meta_title' => [2500, 120], 'meta_description' => [2500, 200], 'image_alt' => [1500, 700], 'site_identity' => [1800, 300], 'advice' => [3000, 1200]];

    protected const BATCH_SECONDS = 150;

    /** صبر پشت‌سرهم وقتی سایت جواب نمی‌دهد (ثانیه)؛ بعد از آخری ایجنت می‌ایستد. زیر STALE_MINUTES می‌ماند. */
    protected const BACKOFF_SECONDS = [60, 120, 240, 480];

    protected const LOG_SIZE = 60;

    public function __construct(
        protected SeoAuditFixService $fixes,
        protected SeoAuditService $audits,
        protected SubscriptionService $subscriptions,
        protected TokenUsageService $usage,
    ) {}

    /**
     * برنامه‌ی ایجنت برای این اسکن: چه کارهایی خودکار انجام می‌شود و چه چیزهایی راهنما می‌خواهد.
     *
     * @return array{steps: list<array>, total: int, manual: int, credit: float, issue_ids: list<int>}
     */
    /** @param  list<string>|null  $codes  فقط این نوع ایرادها (انتخاب کاربر)؛ null = همه */
    public function plan(SeoAudit $audit, ?array $codes = null): array
    {
        $site = $audit->site;
        $issues = $audit->issues()->with('page:id,url,final_url,title,data')->when($codes !== null, fn ($q) => $q->whereIn('code', $codes));
        $ready = [];      // همین الان قابل رفع (سایت وصل، افزونه به‌روز)
        $potential = [];  // بعد از اتصال افزونه‌ی به‌روز قابل رفع
        $manual = 0;
        $doneBefore = $this->fixes->doneBefore($audit);
        $repeated = [];   // قبلاً انجام شده؛ دوباره ساخته و حساب نمی‌شود

        // یک اسکن ۲۰۰۰ صفحه‌ای ۱۳ هزار ایراد دارد و هر ایراد صفحه‌اش را هم با خود می‌آورد؛
        // گرفتن همه در یک get() حافظه‌ی PHP را تمام می‌کرد و صفحه‌ی دکتر سئو خطا می‌داد.
        $issues->chunkById(300, function ($chunk) use (&$ready, &$potential, &$manual, &$repeated, $doneBefore, $site) {
        foreach ($chunk as $issue) {
            if (in_array($issue->fix_status, [SeoAuditIssue::FIX_APPLIED, ...SeoAuditIssue::FIX_BUSY], true)) {
                continue;
            }

            $type = IssueCatalog::fixType($issue->code);

            if ($type === null || ! isset(self::STEPS[$type]) || ! $this->fixes->couldFix($issue, $site)) {
                $manual++;

                continue;
            }

            if (isset($doneBefore[SeoAuditFixService::repeatKey($issue)])) {
                // «بی‌اثر» (از قالب می‌آید) رفع‌شده نیست؛ جزو کارهای دستی است، نه «قبلاً رفع شده»
                if ($doneBefore[SeoAuditFixService::repeatKey($issue)] === true) {
                    $repeated[SeoAuditFixService::changeKey($issue)] = true;
                } else {
                    $manual++;
                }

                continue;
            }

            $key = SeoAuditFixService::changeKey($issue);
            $item = ['id' => $issue->id, 'type' => $type, 'severity' => IssueCatalog::severity($issue->code)];
            $potential[$key] ??= $item;

            if ($this->fixes->prepare($issue, $site)) {
                $ready[$key] ??= $item;
            }
        }
        });

        // ترتیب: اول مرحله‌ها (دیده شدن در گوگل، نام سایت، …)، در هر مرحله اول خطاها
        $order = array_flip(array_keys(self::STEPS));
        $severity = ['error' => 0, 'warning' => 1, 'notice' => 2];
        $sort = fn ($a, $b) => [$order[$a['type']], $severity[$a['severity']]] <=> [$order[$b['type']], $severity[$b['severity']]];
        usort($ready, $sort);

        // سهمیه‌ی کریدیت: مهم‌ترین‌ها تا جایی که کریدیت باقی‌مانده اجازه می‌دهد؛ رفع‌های بدون هوش مصنوعی همیشه
        $remaining = (float) ($this->subscriptions->getActiveSubscription($site->user)?->remainingCredit() ?? 0);
        $costs = [];
        $spent = 0.0;
        $selected = [];

        foreach ($ready as $item) {
            $cost = $costs[$item['type']] ??= $this->creditPerFix($item['type'], $site);

            if ($cost > 0 && $spent + $cost > $remaining) {
                continue;
            }

            $spent += $cost;
            $selected[] = $item;
        }

        return [
            'steps' => $this->stepsOf($selected, $site),
            'potential_steps' => $this->stepsOf(array_values($potential), $site),
            'total' => count($selected),
            'total_possible' => count($ready),
            'potential' => count($potential),
            'limited' => count($selected) < count($ready),
            'remaining_credit' => round($remaining, 1),
            'manual' => $manual,
            'already_fixed' => count($repeated),
            'credit' => round($spent, 1),
            'credit_all' => round(array_sum(array_map(fn ($i) => $costs[$i['type']] ??= $this->creditPerFix($i['type'], $site), $ready)), 1),
            'issue_ids' => array_column($selected, 'id'),
        ];
    }

    /** @param  list<array{type: string}>  $items */
    protected function stepsOf(array $items, Site $site): array
    {
        $steps = [];

        foreach (self::STEPS as $type => $title) {
            $count = count(array_filter($items, fn ($c) => $c['type'] === $type));

            if ($count > 0) {
                $steps[] = ['type' => $type, 'title' => $title, 'count' => $count, 'ai' => isset(self::AI_TOKENS[$type]), 'credit' => round($this->creditPerFix($type, $site) * $count, 1)];
            }
        }

        return $steps;
    }

    /** @param  list<string>|null  $codes  فقط این نوع ایرادها (تیک‌خورده‌ها)؛ null = همه */
    public function start(SeoAudit $audit, ?array $codes = null): SeoAudit
    {
        if ($audit->status !== SeoAudit::STATUS_DONE) {
            throw new RuntimeException('The site scan has to finish first.');
        }

        // ایجنتی که هنوز کار می‌کند (ردیف اسکن بعد از هر تغییر به‌روز می‌شود)؛ گیرکرده از نو شروع می‌شود
        if (in_array($audit->autofix['status'] ?? null, ['running', 'reverting'], true)
            && $audit->updated_at?->gt(now()->subMinutes(SeoAuditService::STALE_MINUTES))) {
            return $audit;
        }

        if (! $this->subscriptions->hasAvailableCredit($audit->site->user)) {
            throw new InsufficientCreditException('Automatic fixes need an active plan with credits. Finding issues is always free.');
        }

        $plan = $this->plan($audit, $codes);

        if ($plan['total'] === 0 && $plan['total_possible'] > 0) {
            throw new InsufficientCreditException('Your remaining credits are not enough to fix these issues; renew or upgrade your plan to continue.');
        }

        if ($plan['total'] === 0 && $plan['already_fixed'] > 0) {
            throw new RuntimeException(self::ALREADY_FIXED);
        }

        if ($plan['total'] === 0) {
            throw new RuntimeException('No automatically fixable issues are left; see the AI guide for the rest.');
        }

        Cache::forget(self::stopKey($audit));
        $log = [['at' => now()->toIso8601String(), 'status' => 'info', 'text' => 'Plan ready: '.$plan['total'].' changes in '.count($plan['steps']).' steps.']];
        if ($plan['already_fixed'] > 0) {
            $log[] = ['at' => now()->toIso8601String(), 'status' => 'info', 'text' => $plan['already_fixed'].' items were already fixed by Sevof; they are not redone or charged again. If they still show up, clear the site cache.'];
        }

        $audit->update(['autofix' => [
            'status' => 'running',
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
            'score_before' => $audit->score,
            'steps' => array_map(fn ($s) => $s + ['done' => 0, 'failed' => 0, 'skipped' => 0], $plan['steps']),
            'total' => $plan['total'],
            'done' => 0,
            'failed' => 0,
            'skipped' => 0,
            'queue' => $plan['issue_ids'],
            'applied_ids' => [],
            'current' => null,
            'log' => $log,
            'verify_audit_id' => null,
            'error' => null,
        ]]);

        SeoAutoFixJob::dispatch($audit->id);

        return $audit->refresh();
    }

    /** یک دسته کار؛ true یعنی کار مانده و Job بعدی ادامه می‌دهد. */
    /** @return int|null  ثانیه تا اجرای بعدی؛ null یعنی کار تمام است */
    public function runBatch(SeoAudit $audit): ?int
    {
        $state = (array) $audit->autofix;

        if (($state['status'] ?? null) !== 'running') {
            return null;
        }

        $site = $audit->site;
        $startedAt = microtime(true);

        while ($state['queue'] !== [] && microtime(true) - $startedAt < self::BATCH_SECONDS) {
            if (Cache::pull(self::stopKey($audit))) {
                $state = $this->log($state, 'info', 'Stopped at your request. The '.$state['done'].' changes already made stay in place and can be reverted.');
                $state['status'] = 'stopped';
                $state['current'] = null;
                $state['queue'] = [];
                $state['finished_at'] = now()->toIso8601String();
                $audit->update(['autofix' => $state]);

                return null;
            }

            $issue = SeoAuditIssue::with('page')->find(array_shift($state['queue']));

            if (! $issue || $issue->fix_status === SeoAuditIssue::FIX_APPLIED) {
                continue;
            }

            $type = (string) IssueCatalog::fixType($issue->code);
            $where = $issue->page ? self::shortPath($issue->page->url) : 'Whole site';
            $state['current'] = ['type' => $type, 'title' => self::STEPS[$type] ?? $type, 'where' => $where];
            $audit->update(['autofix' => $state]);

            if (in_array($type, IssueCatalog::AI_FIXES, true) && ! $this->subscriptions->hasAvailableCredit($site->user)) {
                $state = $this->log($state, 'error', 'Out of credits; the agent stopped. Top up your plan, then press continue.');
                $state['status'] = 'no_credit';
                $state['current'] = null;
                $audit->update(['autofix' => $state]);

                return null;
            }

            try {
                $fix = $this->fixes->prepare($issue, $site) ?? throw new RuntimeException('This can no longer be fixed from here.');
                $issue->update(['fix_status' => SeoAuditIssue::FIX_GENERATING, 'fix_error' => null, 'fix' => $fix]);
                $this->fixes->generate($issue);
                $issue->refresh();
                $issue->update(['fix_status' => SeoAuditIssue::FIX_APPLYING]);
                $this->fixes->apply($issue);
                $issue->refresh();

                $state['done']++;
                $state['waits'] = 0;
                $state['applied_ids'][] = $issue->id;
                $state = $this->bumpStep($state, $type, 'done');
                $state = $this->log($state, 'success', $this->describe($issue, $where), $where);
            } catch (SeoFixSkippedException $e) {
                // رفع‌نشدنی از اینجا (مثلاً بایگانی نویسنده): خطا نیست، رد می‌شود و راهنمایش در جزئیات می‌ماند
                $issue->update(['fix_status' => SeoAuditIssue::FIX_FAILED, 'fix_error' => Str::limit($e->getMessage(), 600)]);
                $state['skipped'] = ($state['skipped'] ?? 0) + 1;
                $state = $this->bumpStep($state, $type, 'skipped');
                $state = $this->log($state, 'skip', 'Skipped: "'.$where.'" — '.Str::limit($e->getMessage(), 160), $where);
            } catch (SiteUnreachableException $e) {
                // سایت ما را محدود کرده یا جواب نمی‌دهد (مثلاً 429 بعد از چند ده درخواست): بقیه‌ی صف را نمی‌سوزانیم؛
                // همین مورد به صف برمی‌گردد و ایجنت صبر می‌کند
                $issue->update(['fix_status' => SeoAuditIssue::FIX_FAILED, 'fix_error' => Str::limit($e->getMessage(), 600)]);
                array_unshift($state['queue'], $issue->id);
                $wait = self::BACKOFF_SECONDS[$state['waits'] ?? 0] ?? null;
                $state['current'] = null;

                if ($wait === null) {
                    $state = $this->log($state, 'error', 'The site did not respond or rate-limited requests several times in a row; the agent stopped. '.count($state['queue']).' items were left untouched; press "Fix with AI" again a little later. '.Str::limit($e->getMessage(), 160));
                    $state['status'] = 'failed';
                    $state['error'] = 'The site did not respond or rate-limited requests (firewall or hosting limit). Changes already made stay in place; try again a little later.';
                    $state['queue'] = [];
                    $state['finished_at'] = now()->toIso8601String();
                    $audit->update(['autofix' => $state]);

                    return null;
                }

                $state['waits'] = ($state['waits'] ?? 0) + 1;
                $state = $this->log($state, 'info', 'The site is not responding or is rate-limiting requests; waiting '.intdiv($wait, 60).' minutes before continuing.');
                $audit->update(['autofix' => $state]);

                return $wait;
            } catch (Throwable $e) {
                $issue->update(['fix_status' => SeoAuditIssue::FIX_FAILED, 'fix_error' => Str::limit($e->getMessage(), 600)]);
                $state['failed']++;
                $state = $this->bumpStep($state, $type, 'failed');
                $state = $this->log($state, 'error', (self::STEPS[$type] ?? $type).' — '.Str::limit($e->getMessage(), 180), $where);
            }

            $audit->update(['autofix' => $state]);
        }

        if ($state['queue'] !== []) {
            return 5;
        }

        // پایان: سایت دوباره اسکن می‌شود تا اثر واقعی تغییرات دیده شود
        $state['current'] = null;
        $state = $this->log($state, 'info', 'All changes applied. The site is being rescanned to confirm the result…');
        $audit->update(['autofix' => $state]);
        $this->warmCache($audit, (array) ($state['applied_ids'] ?? []));

        try {
            $verify = $this->audits->start($site, $audit->max_pages);
            $state['verify_audit_id'] = $verify->id;
            $state['status'] = 'verifying';
        } catch (Throwable $e) {
            $state['status'] = 'done';
        }

        $state['finished_at'] = now()->toIso8601String();
        $audit->update(['autofix' => $state]);

        return null;
    }

    /**
     * ذخیره‌ی هر نوشته کش آن صفحه (LiteSpeed و…) را پاک می‌کند؛ اگر اسکن تأیید اولین بازدیدکننده باشد،
     * صفحه‌ها از نو ساخته و کند دیده می‌شوند و «سرور کند» امتیاز را بی‌دلیل پایین می‌آورد. پس اول یک بار بازشان می‌کنیم.
     */
    protected function warmCache(SeoAudit $audit, array $appliedIds): void
    {
        // toBase: وقتی هیچ تغییری اعمال نشده، مجموعه‌ی خالی Eloquent می‌ماند و unique() روی رشته getKey() صدا می‌زند
        $urls = SeoAuditIssue::with('page')->whereIn('id', $appliedIds)->get()->toBase()
            ->map(fn ($issue) => $issue->page?->final_url ?? $issue->page?->url)
            ->prepend($audit->start_url)
            ->filter()->unique()->take(30);
        $deadline = microtime(true) + 120; // Job در ۳۸۰ ثانیه بسته می‌شود و کار اصلی تا ۱۵۰ ثانیه است

        foreach ($urls as $url) {
            if (microtime(true) > $deadline) {
                break;
            }
            try {
                $this->audits->fetch($url, true, 10);
            } catch (Throwable) {
                // گرم کردن کش اختیاری است؛ اسکن تأیید به هر حال اجرا می‌شود
            }
        }
    }

    public const ALREADY_FIXED ='Sevof already fixed these issues on the site; they are not redone (or charged) again. If they still show up, the site cache (such as LiteSpeed or WP Rocket) is usually serving an old copy: clear the cache and scan again.';

    protected static function stopKey(SeoAudit $audit): string
    {
        return 'seo-autofix-stop-'.$audit->id;
    }

    /** توقف ایجنت پیش از کار بعدی؛ کاری که در حال انجام است تمام می‌شود و تغییرهای انجام‌شده می‌مانند. */
    public function stop(SeoAudit $audit): void
    {
        if (($audit->autofix['status'] ?? null) !== 'running') {
            return;
        }

        Cache::put(self::stopKey($audit), true, now()->addHour());

        // Job گم‌شده (بیش از ۳۰ دقیقه بی‌پیشرفت) هرگز پرچم را نمی‌خواند
        if ($audit->updated_at?->lt(now()->subMinutes(SeoAuditService::STALE_MINUTES))) {
            $state = (array) $audit->autofix;
            $state['status'] = 'stopped';
            $state['current'] = null;
            $state['queue'] = [];
            $audit->update(['autofix' => $state]);
        }
    }

    /**
     * تخمین کریدیت یک رفع (یا «advice» برای راهنما)؛ تنها منبع این عدد برای برنامه‌ی ایجنت، کارت‌ها و پنجره‌ها.
     */
    public function creditPerFix(string $type, Site $site): float
    {
        $tokens = self::AI_TOKENS[$type] ?? null;

        if (! $tokens) {
            return 0.0;
        }

        return $this->usage->estimateCredit($this->fixes->modelFor($site), $tokens[0], $tokens[1]);
    }

    /** برگرداندن همه‌ی تغییرهای این ایجنت، از آخر به اول. */
    public function revertAll(SeoAudit $audit): void
    {
        $state = (array) $audit->autofix;
        $state['status'] = 'reverting';
        $audit->update(['autofix' => $state]);

        foreach (array_reverse((array) ($state['applied_ids'] ?? [])) as $id) {
            $issue = SeoAuditIssue::find($id);
            if (! $issue || $issue->fix_status !== SeoAuditIssue::FIX_APPLIED) {
                continue;
            }
            try {
                $this->fixes->revert($issue);
                $state = $this->log($state, 'info', 'Reverted: '.(self::STEPS[$issue->fix['type'] ?? ''] ?? '').' — '.($issue->page ? self::shortPath($issue->page->url) : 'Whole site'));
            } catch (Throwable $e) {
                $state = $this->log($state, 'error', 'Revert failed: '.Str::limit($e->getMessage(), 160));
            }
            $audit->update(['autofix' => $state]);
        }

        $state['status'] = 'reverted';
        $audit->update(['autofix' => $state]);
    }

    /** وضعیت برای API (بدون صف داخلی). */
    public static function present(?SeoAudit $audit): ?array
    {
        if (! $audit || ! $audit->autofix) {
            return null;
        }

        $state = array_diff_key((array) $audit->autofix, ['queue' => 1, 'applied_ids' => 1]);

        // ایجنتی که ۳۰ دقیقه هیچ پیشرفتی نداشته متوقف شده است (Jobش از دست رفته)؛ دوباره قابل شروع است
        if (in_array($state['status'] ?? null, ['running', 'reverting'], true) && $audit->updated_at?->lt(now()->subMinutes(SeoAuditService::STALE_MINUTES))) {
            $state['status'] = 'failed';
            $state['error'] = 'The agent stopped and did not resume. Changes already made stay in place; you can revert them or press "Fix all" again.';
            $state['current'] = null;
        }

        // اسکن تأیید تمام شد → کار ایجنت تمام است و امتیاز بعد از رفع معلوم
        if (! empty($state['verify_audit_id'])) {
            $verify = SeoAudit::find($state['verify_audit_id']);
            $state['score_after'] = $verify?->score;
            if (($state['status'] ?? null) === 'verifying' && (! $verify || ! $verify->isRunning())) {
                $state['status'] = 'done';
            }
        }

        return ['audit_id' => $audit->id, 'can_revert' => ! empty($audit->autofix['applied_ids']) && in_array($state['status'] ?? '', ['done', 'verifying', 'no_credit', 'failed', 'stopped'], true)] + $state;
    }

    protected function describe(SeoAuditIssue $issue, string $where): string
    {
        $fix = (array) $issue->fix;
        $proposal = (array) ($fix['proposal'] ?? []);

        return match ($fix['type'] ?? null) {
            'meta_title' => 'Title for "'.$where.'" written: "'.Str::limit((string) ($proposal['value'] ?? ''), 70).'"',
            'meta_description' => 'Description for "'.$where.'" written: "'.Str::limit((string) ($proposal['value'] ?? ''), 90).'"',
            'image_alt' => count((array) ($proposal['alts'] ?? [])).' images on "'.$where.'" got alt text.',
            'h1_demote' => 'Extra H1 headings on "'.$where.'" were turned into H2.',
            'arabic_chars' => (int) ($proposal['count'] ?? 0).' Arabic letters on "'.$where.'" were converted to Persian.',
            'image_dimensions' => count((array) ($proposal['dimensions'] ?? [])).' images on "'.$where.'" got dimensions.',
            default => (string) ($proposal['summary'] ?? 'Done.'),
        };
    }

    protected function bumpStep(array $state, string $type, string $field): array
    {
        foreach ($state['steps'] as $i => $step) {
            if ($step['type'] === $type) {
                $state['steps'][$i][$field] = ($step[$field] ?? 0) + 1;
            }
        }

        return $state;
    }

    protected function log(array $state, string $status, string $text, ?string $where = null): array
    {
        $state['log'][] = ['at' => now()->toIso8601String(), 'status' => $status, 'text' => $text] + ($where ? ['where' => $where] : []);
        $state['log'] = array_slice($state['log'], -self::LOG_SIZE);

        return $state;
    }

    public static function shortPath(string $url): string
    {
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));

        return $path === '' || $path === '/' ? 'Home page' : Str::limit(rtrim($path, '/'), 60);
    }
}
