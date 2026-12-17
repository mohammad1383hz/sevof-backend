<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ArticleIdeaResource;
use App\Models\Article;
use App\Models\ArticleIdea;
use App\Models\Site;
use App\Services\AI\ArticleActionExecutor;
use App\Services\AI\ArticlePlannerService;
use App\Services\AI\ArticleWriterService;
use App\Services\AI\ChatModelResolver;
use App\Services\SubscriptionService;
use App\Support\ContentLanguage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * پیام آزاد در چت محتوای سایت: اول تشخیص می‌دهد کاربر چه می‌خواهد.
 * پیشنهاد موضوع / شکاف رقبا → همان مسیرهای قبلی (فرانت اجرا می‌کند)؛ «این مقاله را بنویس» → موضوع (ایده) ساخته یا
 * از ایده‌های آماده انتخاب می‌شود و فرانت تنظیمات تولید مقاله را باز می‌کند؛ متن مقاله هرگز در چت نوشته نمی‌شود.
 * تغییر یک مقاله (مثل ساخت یا ویرایش تصویرش) → Planner + Executor همان مقاله؛ بقیه → جواب کوتاه به سؤال کاربر.
 */
class ContentChatAssistantController extends Controller
{
    public const INTENTS = ['ideas', 'competitor_gap', 'write_article', 'article_edit', 'chat'];

    public function reply(
        Request $request,
        Site $site,
        ArticleWriterService $writer,
        ArticlePlannerService $planner,
        ArticleActionExecutor $executor,
        SubscriptionService $subscriptions,
    ): JsonResponse {
        abort_if($site->user_id !== $request->user()->id, 403, 'Access denied.');

        $data = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
            'history' => ['nullable', 'array', 'max:20'],
            'history.*.role' => ['required', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:4000'],
        ]);

        if (! $subscriptions->hasAvailableCredit($request->user())) {
            return response()->json(['code' => 'insufficient_credit', 'message' => 'You do not have an active plan or enough credits. Please renew your plan.'], 402);
        }

        app()->bind('current_ai_user', fn () => $request->user());

        $articles = Article::where('website_id', $site->id)->whereNotNull('title')->latest('id')->limit(40)->get(['id', 'title']);
        // موضوع‌های پیشنهادی که هنوز مقاله ندارند؛ «برای موضوع دوم مقاله بنویس» یعنی همین‌ها
        $ideas = ArticleIdea::where('website_id', $site->id)
            ->where('status', '!=', 'rejected')
            ->whereDoesntHave('article', fn ($q) => $q->where('status', '!=', Article::STATUS_FAILED))
            ->latest('id')->limit(30)->get(['id', 'title']);
        $history = collect($data['history'] ?? [])
            ->map(fn ($m) => ($m['role'] === 'user' ? 'کاربر' : 'دستیار').': '.mb_substr($m['content'], 0, 600))
            ->implode("\n");

        try {
            $decision = $writer->chat(
                model: ChatModelResolver::resolve(null, $subscriptions->hasActivePaidPlan($request->user())),
                system: self::SYSTEM,
                user: implode("\n\n", [
                    "سایت: {$site->domain}",
                    "مقاله‌های سایت (id | عنوان):\n".$articles->map(fn ($a) => "{$a->id} | {$a->title}")->implode("\n"),
                    "موضوع‌های پیشنهادی آماده که هنوز مقاله ندارند (id | عنوان):\n".($ideas->map(fn ($i) => "{$i->id} | {$i->title}")->implode("\n") ?: '-'),
                    "گفتگوی قبلی:\n".($history ?: '-'),
                    "پیام جدید کاربر:\n{$data['message']}",
                ]),
                schemaName: 'content_chat_intent',
                schema: [
                    'type' => 'object',
                    'properties' => [
                        'intent' => ['type' => 'string', 'enum' => self::INTENTS],
                        'article_id' => ['type' => ['integer', 'null']],
                        'idea_id' => ['type' => ['integer', 'null']],
                        'topic' => ['type' => ['string', 'null']],
                        'instructions' => ['type' => ['string', 'null']],
                        'reply' => ['type' => 'string'],
                    ],
                    'required' => ['intent', 'article_id', 'idea_id', 'topic', 'instructions', 'reply'],
                    'additionalProperties' => false,
                ],
                temperature: 0.4,
                maxTokens: 1500,
                language: ContentLanguage::forSite($site),
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Something went wrong while processing the message. Please try again.'], 500);
        }

        $intent = in_array($decision['intent'] ?? null, self::INTENTS, true) ? $decision['intent'] : 'chat';
        $reply = (string) ($decision['reply'] ?? '');
        $article = $intent === 'article_edit' ? $articles->firstWhere('id', (int) ($decision['article_id'] ?? 0)) : null;

        if ($intent === 'write_article') {
            return $this->writeArticle($site, $ideas, $decision);
        }

        if ($intent === 'article_edit' && ! $article) {
            return response()->json(['intent' => 'chat', 'reply' => $reply ?: 'Which article do you mean? Please type its title.']);
        }

        if ($article) {
            set_time_limit(300);
            $article = Article::find($article->id);

            try {
                $plan = $planner->plan($article, [], $data['message']);
                $results = $executor->execute($article, $plan['actions'], ChatModelResolver::resolve(null, $subscriptions->hasActivePaidPlan($request->user())));
            } catch (Throwable $e) {
                report($e);

                return response()->json(['message' => 'Changing the article failed. Please try again.'], 500);
            }

            $failed = collect($results)->where('ok', false)->pluck('error')->filter()->unique();

            if (collect($results)->contains('ok', true)) {
            }

            return response()->json([
                'intent' => 'article_edit',
                'reply' => $failed->isNotEmpty() ? 'Not done: '.$failed->implode(' ') : $plan['reply'],
                'article' => ['id' => $article->token ?? $article->id, 'title' => $article->title],
                'actions' => $results,
            ]);
        }

        return response()->json(['intent' => $intent, 'reply' => $reply]);
    }

    /** موضوع مقاله را آماده می‌کند (ایده‌ی موجود یا تازه از حرف کاربر)؛ تولید خود مقاله با تأیید تنظیمات در فرانت شروع می‌شود. */
    private function writeArticle(Site $site, $ideas, array $decision): JsonResponse
    {
        $topic = trim((string) ($decision['topic'] ?? ''));
        $instructions = mb_substr(trim((string) ($decision['instructions'] ?? '')), 0, 2000);
        $picked = $ideas->firstWhere('id', (int) ($decision['idea_id'] ?? 0));

        if (! $picked && $topic === '') {
            return response()->json(['intent' => 'chat', 'reply' => 'What topic should the article be about? Please type the topic or title.']);
        }

        $idea = $picked ? ArticleIdea::find($picked->id) : $this->ideaFromChat($site, $topic, $instructions);

        return response()->json([
            'intent' => 'write_article',
            'reply' => "Article topic: \"{$idea->title}\"\nThe article settings are open; once you confirm, the brief, outline and full article are created.",
            'idea' => new ArticleIdeaResource($idea->load(['article', 'relatedLinks'])),
            'instructions' => $instructions !== '' ? $instructions : null,
        ]);
    }

    private function ideaFromChat(Site $site, string $topic, string $instructions): ArticleIdea
    {
        $primary = (array) ($site->ensureEntity()?->primary_entity ?? []);

        return ArticleIdea::create([
            'website_id' => $site->id,
            // batch 0: جزو هیچ دسته‌ی «پیشنهاد موضوع» نیست و سهمیه‌ی تولید ایده را مصرف نمی‌کند
            'batch' => 0,
            'source' => 'user',
            'title' => mb_substr($topic, 0, 250),
            'entity_name' => mb_substr((string) ($primary['name'] ?? $site->domain), 0, 250),
            'entity_scope' => 'primary',
            'entity_type' => $primary['type'] ?? null,
            'priority' => 50,
            'outline' => [],
            'status' => 'suggested',
            'ai_raw_response' => ['generation_mode' => 'chat_topic', 'user_instructions' => $instructions],
        ]);
    }

    private const SYSTEM = <<<'PROMPT'
تو دستیار سئو و محتوای «Sevof» برای همین سایت هستی. تو مقاله را در گفتگو نمی‌نویسی؛ Sevof خودش مقاله را با بریف، ساختار، تصویر و انتشار در سایت تولید می‌کند. پیام کاربر را (با توجه به گفتگوی قبلی) بخوان و دقیقاً یکی از intentها را انتخاب کن:
- write_article: کاربر می‌خواهد درباره‌ی موضوع مشخصی مقاله نوشته یا تولید شود؛ مثلاً «درباره‌ی X مقاله بنویس»، «این مقاله را تولید کن»، «برای موضوع دوم مقاله بساز»، یا «بنویس»، «بفرست»، «کامل بنویس» در ادامه‌ی گفتگویی که موضوع مقاله در آن معلوم است. اگر منظور یکی از «موضوع‌های پیشنهادی آماده» است، idea_id را همان بگذار و topic را null. وگرنه topic = عنوان دقیق و سئوپسند مقاله به زبان سایت، دقیقاً بر اساس موضوع خود کاربر (معنی را تغییر نده و موضوع دیگری نساز). instructions = همه‌ی خواسته‌های کاربر درباره‌ی همین مقاله در کل گفتگو، کوتاه و فهرست‌وار: بخش‌ها و نکاتی که باید پوشش دهد، نام‌های مشخص (مثلاً هتل‌ها یا محصولات)، لینک منابع عیناً و کامل، لحن، طول؛ اگر چیزی نگفته null. reply خالی.
- ideas: کاربر موضوع، ایده یا پیشنهاد مقاله‌ی تازه می‌خواهد (مثلاً «موضوع مقاله بده»، «چی بنویسم»، «ایده‌ی ترند»)، یا مقاله می‌خواهد ولی موضوعش معلوم نیست (مثلاً «یک مقاله برایم بنویس»). reply خالی بگذار.
- competitor_gap: کاربر بررسی رقبا یا شکاف محتوایی با رقبا را می‌خواهد. reply خالی بگذار.
- article_edit: کاربر می‌خواهد یکی از مقاله‌های موجود سایت (فهرست «مقاله‌های سایت») تغییر کند، از جمله ساخت، اضافه کردن یا ویرایش تصویر/عکس آن، یا تغییر عنوان، متا یا بخشی از متنش. article_id همان مقاله از فهرست است (از عنوان یا گفتگوی قبلی پیدا کن). اگر معلوم نیست کدام مقاله، intent را chat بگذار و در reply بپرس کدام مقاله.
- chat: فقط وقتی کاربر سؤال یا مشورت سئو دارد. در reply مستقیم و دقیق به همان سؤال جواب بده (حداکثر حدود ۱۲۰ کلمه، به زبان کاربر). اگر کاربر تصویر می‌خواهد ولی به مقاله‌ی خاصی ربط ندارد، بگو تصویرها برای مقاله ساخته می‌شوند و بپرس برای کدام مقاله.
قوانین reply:
- هرگز متن، پیش‌نویس، مقدمه، ساختار یا تیترهای مقاله را در reply ننویس و پیشنهاد نوشتنش در گفتگو را هم نده؛ هر درخواست نوشتن مقاله write_article (یا اگر موضوع معلوم نیست ideas) است.
- از خودت پیشنهاد، سؤال اضافه یا «اگر بخواهی…» اضافه نکن؛ فقط جواب همان سؤال.
article_id فقط برای article_edit پر می‌شود؛ idea_id، topic و instructions فقط برای write_article؛ در بقیه null.
PROMPT;
}
