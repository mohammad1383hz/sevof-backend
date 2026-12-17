<?php

namespace App\Jobs\AgentWP;

use App\Jobs\GenerateArticleIdeasJob;
use App\Jobs\StartArticleGenerationJob;
use App\Models\AgentSetting;
use App\Models\Article;
use App\Models\ArticleIdea;
use App\Models\EntityKeyword;
use App\Models\Site;
use App\Services\AI\EntitySelectionService;
use App\Services\AI\ChatModelResolver;
use App\Services\Image\ImageModelResolver;
use App\Services\SubscriptionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RunAgentArticleGenerationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public Site $site,
        public AgentSetting $setting,
        public bool $isRetryAfterIdeaGeneration = false,
        ?array $entity = null,
        ?int $manualKeywordId = null,
        ?int $batch = null,
    ) {
        $this->entity = $entity;
        $this->manualKeywordId = $manualKeywordId;
        $this->batch = $batch;
    }

    /** Entity این دور (همان که برایش ایده ساخته شد)؛ property معمولی تا جاب‌های قدیمیِ توی صف هم unserialize شوند. */
    public ?array $entity = null;

    /** کلمه‌ی کلیدی دستی‌ای که ایده‌های batch این دور برایش ساخته شد. */
    public ?int $manualKeywordId = null;

    public ?int $batch = null;

    public function handle(SubscriptionService $subscriptionService): void
    {
        // ⬅️ گارد امنیتی جدید: این جاب ممکنه قبلاً توی صف مونده باشه، یا از طریق
        // زنجیره‌ی خودتکرار (Bus::chain -> new self(...)) دیسپچ شده باشه.
        // چون مدل‌ها موقع dequeue شدن دوباره از دیتابیس خونده می‌شن (SerializesModels)،
        // اینجا refresh می‌کنیم و وضعیتِ *فعلیِ* agent_enabled / articles_enabled رو
        // چک می‌کنیم. بدون این چک، حتی بعد از خاموش کردن Agent توسط کاربر،
        // جاب‌های قبلاً دیسپچ‌شده یا زنجیره‌شده همچنان مقاله تولید می‌کنن.
        $this->site->refresh();
        $this->setting->refresh();

        if (! $this->setting->isActive()) {
            $this->logSkip('agent disabled');

            return;
        }

        $user = $this->site->user;

        if (! $subscriptionService->hasAvailableCredit($user)) {
            $this->logSkip('no credit, agent disabled');
            $this->disableAgentForUser();

            return;
        }

        // کلمه‌ی کلیدی دستیِ صاحب سایت بر چرخش خودکار مقدم است: برای هرکدام یک بار ایده‌ی اختصاصی ساخته می‌شود
        if (! $this->isRetryAfterIdeaGeneration && ($manual = $this->nextManualKeyword())) {
            $entity = $this->entityFor($manual);
            $nextBatch = $this->site->reserveIdeaBatch();

            Bus::chain([
                new GenerateArticleIdeasJob(
                    $this->site,
                    $nextBatch,
                    prompt: "کلمه‌ی کلیدی هدف که صاحب سایت دستی اضافه کرده: «{$manual->base_keyword}». هر ایده باید دقیقاً همین عبارت (یا رایج‌ترین شکل جست‌وجوی آن) را در ابتدای عنوان هدف بگیرد، هرکدام با نیت جست‌وجوی متفاوت.",
                    entityName: $entity['name'] ?? null,
                    entityScope: $entity['scope'] ?? null,
                    source: 'agent',
                ),
                new self($this->site, $this->setting, true, $entity, $manual->id, $nextBatch),
            ])->onConnection($this->connection)->dispatch();

            return;
        }

        // ایده‌ای که همین الان برای کلمه‌ی دستی ساخته شد؛ اگر نشد، یک روز کنار می‌رود و دور عادی ادامه می‌یابد
        $idea = null;
        if ($this->manualKeywordId && $this->batch) {
            $idea = ArticleIdea::where('website_id', $this->site->id)
                ->where('batch', $this->batch)
                ->availableForAutopilot()
                ->orderByDesc('priority')
                ->first();

            if ($idea || $this->hasIdeasAwaitingApproval($this->batch)) {
                // در حالت تأیید موضوع، ایده‌های همین کلمه ساخته شده‌اند و منتظر تأییدند؛ فردا دوباره ساخته نشوند
                EntityKeyword::whereKey($this->manualKeywordId)->update(['used_at' => now()]);
            } else {
                Cache::put("autopilot:manual-keyword-failed:{$this->manualKeywordId}", true, now()->addDay());
                $this->logSkip('no idea for manual keyword, falling back', [
                    'manual_keyword_id' => $this->manualKeywordId,
                    'idea_generation_error' => $this->site->idea_generation_error,
                ]);
            }
        }

        // چرخش بین Entityها (Primary + Coreها)؛ بدون این، AI همیشه فقط Primary را انتخاب می‌کرد
        // و برای سایت‌های چنددسته‌ای همه‌ی مقاله‌ها درباره‌ی یک موضوع می‌شد.
        // دور دوم همان Entity دور اول را نگه می‌دارد (null یعنی «همه‌ی Entityها»، دوباره انتخاب نمی‌شود)
        $entity = $this->isRetryAfterIdeaGeneration ? $this->entity : $this->pickEntity();

        $idea ??= $this->pickIdea($entity);

        // حالت «تأیید موضوع»: فقط ایده‌ی تأییدشده (از هر Entity) نوشته می‌شود. تا وقتی موضوعی منتظر تأیید است،
        // یا همین الان ایده‌ی تازه برای تأیید ساخته شد، مقاله‌ای ساخته نمی‌شود و ایده‌ی تازه هم انباشته نمی‌شود.
        if (! $idea && $this->setting->require_idea_approval) {
            $idea = $this->pickIdea(null);

            if (! $idea && ($this->isRetryAfterIdeaGeneration || $this->hasIdeasAwaitingApproval())) {
                $this->logSkip('waiting for topic approval');

                return;
            }
        }

        // ایده‌ی این Entity تمام شده یا تولیدش شکست خورده؛ به‌جای ساکت ماندن، ایده‌ی آزادِ Entity دیگری را برمی‌داریم
        if (! $idea && $entity && $this->isRetryAfterIdeaGeneration) {
            $idea = $this->pickIdea(null);
        }

        // Entity باریک (مثلاً یک محصول) ممکن است موضوع تازه نداشته باشد؛ یک بار بدون قید Entity می‌سازیم
        if (! $idea && $entity && $this->isRetryAfterIdeaGeneration) {
            EntitySelectionService::markExhausted($this->site, $entity);

            Log::warning('Autopilot: entity exhausted, generating ideas across all entities', [
                'site_id' => $this->site->id,
                'entity' => $entity,
                'idea_generation_error' => $this->site->idea_generation_error,
            ]);

            Bus::chain([
                new GenerateArticleIdeasJob($this->site, $this->site->reserveIdeaBatch(), source: 'agent'),
                new self($this->site, $this->setting, true, null),
            ])->onConnection($this->connection)->dispatch();

            return;
        }

        if (! $idea) {
            if ($this->isRetryAfterIdeaGeneration) {
                $this->logSkip('no idea available after idea generation', [
                    'entity' => $entity,
                    'idea_generation_error' => $this->site->idea_generation_error,
                ]);
                // حتی با همه‌ی Entityها ایده‌ای نشد؛ catch-up تا فردا دوباره AI صدا نمی‌زند
                Cache::put("autopilot:no-ideas:{$this->site->id}", true, now()->addDay());

                return;
            }

            $nextBatch = $this->site->reserveIdeaBatch();

            Bus::chain([
                new GenerateArticleIdeasJob($this->site, $nextBatch, entityName: $entity['name'] ?? null, entityScope: $entity['scope'] ?? null, source: 'agent'),
                new self($this->site, $this->setting, true, $entity),
            ])->onConnection($this->connection)->dispatch();

            return;
        }

        $existing = Article::where('article_idea_id', $idea->id)
            ->whereNotIn('status', [Article::STATUS_FAILED])
            ->first();

        if ($existing) {
            $this->logSkip('idea already has an article', ['idea_id' => $idea->id]);

            return;
        }

        $isProUser = $subscriptionService->hasActivePaidPlan($user);
        $resolvedApiModel = ChatModelResolver::resolve($this->setting->content_model, $isProUser);

        if ($this->setting->image_generation_enabled) {
            [$resolvedImageModel, $resolvedImageCount] = ImageModelResolver::resolve(
                $this->setting->image_model,
                $this->setting->images_per_article,
                $isProUser,
            );

            $imageUserPrompt = $this->normalizeUserPrompt($this->setting->image_user_prompt, 500);
        } else {
            // ستون image_model در articles نال نمی‌پذیرد؛ مثل مقاله‌ی دستیِ «بدون تصویر» مدل حفظ می‌شود تا بعداً تصویر شاخص ساخته شود
            [$resolvedImageModel] = ImageModelResolver::resolve($this->setting->image_model, 1, $isProUser);
            $resolvedImageCount = 0;
            $imageUserPrompt = null;
        }

        // ⬅️ prompt دلخواه مقاله و بازه‌ی تعداد بخش‌ها، از تنظیمات agent خونده می‌شه
        $articleUserPrompt = $this->normalizeUserPrompt($this->setting->article_user_prompt, 2000);
        $minSections = $this->setting->min_sections;
        $maxSections = $this->setting->max_sections;

        $article = Article::create([
            'article_idea_id' => $idea->id,
            'website_id' => $this->site->id,
            'title' => $idea->title,
            'meta_description' => $idea->meta_description,
            'status' => Article::STATUS_PENDING,
            'selected_model' => $resolvedApiModel,
            'image_model' => $resolvedImageModel,
            'image_count' => $resolvedImageCount,
            'image_user_prompt' => $imageUserPrompt,
            'cover_aspect_ratio' => $this->setting->cover_aspect_ratio ?? '1:1',
            'article_user_prompt' => $articleUserPrompt, // ⬅️ جدید
            'min_sections' => $minSections,               // ⬅️ جدید
            'max_sections' => $maxSections,                // ⬅️ جدید
            'source' => Article::SOURCE_AGENT,
        ]);

        StartArticleGenerationJob::dispatch($article)->onConnection($this->connection);
    }

    protected function pickIdea(?array $entity): ?ArticleIdea
    {
        // ایده‌های ردشده یا «برای اتوماسیون ممنوع» توسط کاربر هرگز انتخاب نمی‌شوند
        return ArticleIdea::where('website_id', $this->site->id)
            ->availableForAutopilot()
            ->when($entity, fn ($q) => $q->where('entity_scope', $entity['scope'])->where('entity_name', $entity['name']))
            // بهترین ایده (اولویت AI ترکیب‌شده با حجم جست‌وجو) اول؛ انتخاب تصادفی ایده‌ی ضعیف را هم برمی‌داشت
            ->orderByDesc('priority')
            ->orderBy('id')
            ->first();
    }

    protected function hasIdeasAwaitingApproval(?int $batch = null): bool
    {
        return ArticleIdea::where('website_id', $this->site->id)
            ->where('awaiting_approval', true)
            ->when($batch, fn ($q) => $q->where('batch', $batch))
            ->exists();
    }

    /** قدیمی‌ترین کلمه‌ی دستی‌ای که هنوز مقاله نگرفته (و امروز ناموفق نبوده). */
    protected function nextManualKeyword(): ?EntityKeyword
    {
        return EntityKeyword::where('site_id', $this->site->id)
            ->where('is_manual', true)
            ->whereNull('used_at')
            ->orderBy('id')
            ->get()
            ->first(fn (EntityKeyword $keyword) => ! Cache::has("autopilot:manual-keyword-failed:{$keyword->id}"));
    }

    /** Entity کلمه‌ی دستی، فقط اگر هنوز در تحلیل سایت هست؛ وگرنه null (ایده از بین همه‌ی Entityها). */
    protected function entityFor(EntityKeyword $keyword): ?array
    {
        return collect(app(EntitySelectionService::class)->entitiesForSite($this->site))
            ->first(fn (array $e) => $e['name'] === $keyword->entity_name && $e['scope'] === $keyword->entity_scope);
    }

    /** هر خروج بدون مقاله لاگ می‌شود: grep "Autopilot: article skipped" */
    protected function logSkip(string $reason, array $context = []): void
    {
        Log::warning('Autopilot: article skipped', [
            'site_id' => $this->site->id,
            'setting_id' => $this->setting->id,
            'reason' => $reason,
            ...$context,
        ]);
    }

    /** Entityای که از همه دیرتر ایده گرفته (یا هرگز نگرفته)؛ بدون Entity → رفتار قبلی (همه‌ی Entityها). */
    protected function pickEntity(): ?array
    {
        try {
            return app(EntitySelectionService::class)->pickAutomationEntity($this->site);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * وقتی کردیت/اشتراک کافی نیست، Agent رو برای این سایت خاموش کن
     * تا دوباره توی run بعدی autopilot تلاش نکنه و جاب اضافه دیسپچ نشه.
     */
    protected function disableAgentForUser(): void
    {
        if (! $this->setting->agent_enabled) {
            return; // از قبل خاموشه، کاری لازم نیست
        }

        $this->setting->update([
            'agent_enabled' => false,
            'next_articles_run_at' => null, // اختیاری: ریست زمان‌بندی
        ]);

        // اینجا نوتیفیکیشن به کاربر بده که Agent به خاطر نبود کردیت/اشتراک خاموش شد
        // $this->site->user->notify(new \App\Notifications\AgentAutoDisabledNotification($this->site));
    }

    /**
     * پاک‌سازی مشترک prompt متنی ورودی نامطمئن (تگ/خط‌جدید/فاصله‌ی اضافه حذف می‌شود).
     */
    protected function normalizeUserPrompt(?string $value, int $maxLength): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $value)));
        $value = str_replace(['<', '>'], '', $value);
        $value = mb_substr($value, 0, $maxLength);

        return $value !== '' ? $value : null;
    }
}
