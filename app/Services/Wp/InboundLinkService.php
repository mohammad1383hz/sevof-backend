<?php

namespace App\Services\Wp;

use App\Models\Article;
use App\Models\ArticleRefresh;
use App\Models\Site;
use App\Models\WordpressArticle;
use App\Services\AI\ArticleWriterService;
use App\Services\AI\ChatModelResolver;
use App\Services\AI\PastArticleRefreshService;
use App\Services\InternalLinkCandidates;
use App\Services\SearchConsoleInsightsService;
use App\Services\SubscriptionService;
use App\Support\ContentLanguage;
use App\Support\PageUrl;
use App\Support\PostHtml;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * مقاله‌ی تازه‌ی یوتیکس از چند پست قدیمی و مرتبط خود سایت لینک می‌گیرد، تا گوگل از صفحه‌هایی که قبلاً
 * می‌شناسد به آن برسد (مقاله‌ی بی‌لینک «یتیم» است و دیر یا هرگز ایندکس نمی‌شود).
 *
 * در هر پست فقط یک لینک: اول همان عبارت کلیدی مقاله اگر عیناً در یک پاراگراف پست هست (بدون AI)،
 * وگرنه یک جمله‌ی کوتاه با ارزان‌ترین مدل. هر تغییر یک ArticleRefresh است: در تاریخچه‌ی مقاله‌های گذشته
 * دیده می‌شود، قابل برگرداندن است و اگر پست در وردپرس هم‌زمان ویرایش شده باشد چیزی نوشته نمی‌شود.
 */
class InboundLinkService
{
    public const MAX_POSTS = 3;

    /** پست‌هایی که بررسی می‌شوند تا سه‌تای مناسب پیدا شود (هر کدام یک درخواست به سایت). */
    private const MAX_TRIES = 6;

    private const MAX_AI_PARAGRAPHS = 6;

    public function __construct(
        protected PastPostsService $posts,
        protected InternalLinkCandidates $candidates,
        protected ArticleWriterService $writer,
        protected SubscriptionService $subscriptions,
    ) {}

    /** @return array<int, ArticleRefresh> لینک‌هایی که روی سایت نشست */
    public function run(Article $article, bool $allowAi = true, int $max = self::MAX_POSTS): array
    {
        $site = $article->site;
        $url = SearchConsoleInsightsService::publicUrl($article);

        if (! $site || ! $url || $article->publish_status !== 'published' || ! $this->posts->connection($site)) {
            return [];
        }

        $user = $site->user;
        $allowAi = $allowAi && $user && $this->subscriptions->hasAvailableCredit($user);
        if ($allowAi) {
            app()->bind('current_ai_user', fn () => $user);
        }

        $phrases = $this->anchorPhrases($article);
        $done = [];

        foreach ($this->candidatePosts($site, $article, $url) as $post) {
            if (count($done) >= $max) {
                break;
            }

            try {
                $refresh = $this->linkFrom($post, $article, $url, $phrases, $allowAi);
            } catch (Throwable $e) {
                Log::warning('InboundLinkService: post skipped', ['article_id' => $article->id, 'post_id' => $post->id, 'error' => $e->getMessage()]);
                $refresh = null;
            }

            if ($refresh?->status === ArticleRefresh::STATUS_APPLIED) {
                $done[] = $refresh;
            }
        }

        Log::info('InboundLinkService: done', ['article_id' => $article->id, 'links' => count($done)]);

        return $done;
    }

    /**
     * مرتبط‌ترین پست‌های قدیمی: اول آن‌هایی که خود مقاله به‌شان لینک داده (رابطه‌ی دوطرفه)، بعد شباهت موضوعی.
     *
     * @return Collection<int, WordpressArticle>
     */
    protected function candidatePosts(Site $site, Article $article, string $url): Collection
    {
        $posts = WordpressArticle::where('site_id', $site->id)
            ->where('managed', false)
            ->where(fn ($q) => $q->whereNull('editable')->orWhere('editable', true))
            ->get(['id', 'site_id', 'wp_post_id', 'title', 'url', 'editable', 'published_at', 'modified_at'])
            ->keyBy(fn (WordpressArticle $p) => PageUrl::hash($p->url));

        $busy = ArticleRefresh::where('site_id', $site->id)->whereIn('status', ArticleRefresh::OPEN_STATUSES)->pluck('wordpress_article_id')->filter()->flip();

        $related = collect($article->idea?->relatedLinks ?? [])->pluck('url');
        $topic = implode(' ', array_filter([$article->title, $article->focus_keyword, collect($article->outline ?? [])->pluck('heading')->implode(' ')]));
        // فقط پست‌ها: مقاله‌های یوتیکس (که خودشان یتیم‌اند و در رتبه‌بندی بالا می‌آیند) جای پست‌ها را نگیرند
        $similar = collect($this->candidates->forPage($site, $url, $topic, onlyKind: 'post'))->pluck('url');

        return $related->concat($similar)
            ->map(fn ($u) => $posts->get(PageUrl::hash($u)))
            ->filter()
            ->unique('id')
            ->reject(fn (WordpressArticle $p) => $busy->has($p->id))
            ->take(self::MAX_TRIES)
            ->values();
    }

    /** عبارت‌هایی که اگر عیناً در پست باشند، بهترین انکر طبیعی‌اند (دست‌کم دو کلمه؛ یک کلمه زیادی کلی است). */
    protected function anchorPhrases(Article $article): array
    {
        $clean = fn (?string $t) => trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[؟?!:،,|«»"()]+/u', ' ', (string) $t)));

        return collect([
            $article->focus_keyword,
            $article->idea?->score_breakdown['demand']['phrase'] ?? null,
            $article->title,
        ])->map($clean)
            ->filter(fn ($p) => count(preg_split('/[\s\x{200c}]+/u', $p)) >= 2)
            ->unique()
            ->values()
            ->all();
    }

    protected function linkFrom(WordpressArticle $post, Article $article, string $url, array $phrases, bool $allowAi): ?ArticleRefresh
    {
        $connection = $this->posts->connection($post->site);
        $remote = $this->posts->fetch($connection, (int) $post->wp_post_id);

        if (empty($remote['editable'])) {
            $post->update(['editable' => false, 'not_editable_reason' => $remote['not_editable_reason'] ?? null]);

            return null;
        }

        $content = (string) ($remote['content'] ?? '');
        if ($content === '' || $this->alreadyLinks($content, $url)) {
            return null;
        }

        $sections = PostHtml::split($content);
        $refresh = ArticleRefresh::create([
            'site_id' => $post->site_id,
            'source' => ArticleRefresh::SOURCE_WP_POST,
            'wordpress_article_id' => $post->id,
            'status' => ArticleRefresh::STATUS_GENERATING,
            'trigger' => ArticleRefresh::TRIGGER_LINK,
            'reason' => ArticleRefresh::REASON_INBOUND_LINK,
            'before' => [
                'content' => $content,
                'modified' => (string) ($remote['modified'] ?? ''),
                'seo_plugin' => $remote['seo']['plugin'] ?? null,
                'meta' => ['title' => (string) ($remote['title'] ?? $post->title)],
                'sections' => array_map(fn (array $s) => ['id' => $s['id'], 'type' => $s['type'], 'heading' => $s['heading'], 'content' => $s['html']], $sections),
            ],
        ]);

        $change = $this->exactAnchor($sections, $phrases, $url)
            ?? ($allowAi ? $this->sentenceAnchor($sections, $article, $url, $refresh) : null);

        if ($change === null) {
            $refresh->delete();

            return null;
        }

        [$section, $oldParagraph, $newParagraph, $anchor, $how] = $change;
        $newHtml = $this->replaceOnce($section['html'], $oldParagraph, $newParagraph);
        $why = 'لینک به مقاله‌ی تازه‌ی «'.$article->title.'» تا گوگل از این پست به آن برسد و زودتر ایندکسش کند.';

        $refresh->update([
            'status' => ArticleRefresh::STATUS_APPLYING,
            'summary' => $why,
            'after' => [
                'meta' => [],
                'sections' => [[
                    'id' => $section['id'],
                    'heading' => $section['heading'],
                    'content' => $newHtml,
                    'instruction' => $why,
                    'display' => $this->replaceOnce($section['html'], $oldParagraph, '<div data-yx-edit="replace" data-yx-n="1">'.$newParagraph.'</div>'),
                    'edits' => [['n' => 1, 'action' => 'replace', 'why' => $why, 'before' => $oldParagraph, 'after' => $newParagraph]],
                ]],
                'links' => [['n' => 1, 'anchor' => $anchor, 'url' => $url, 'title' => $article->title, 'kind' => 'sevof', 'section' => $section['heading'], 'how' => $how]],
            ],
            'credit_used' => $how === 'sentence' ? app(PastArticleRefreshService::class)->creditUsed($refresh) : 0,
        ]);

        app(PastArticleRefreshService::class)->apply($refresh->fresh());

        return $refresh->fresh();
    }

    /**
     * عبارت کلیدی مقاله که عیناً در متن یک پاراگراف (نه تیتر، نه داخل لینک دیگر) آمده، لینک می‌شود.
     *
     * @return array{0: array, 1: string, 2: string, 3: string, 4: string}|null [بخش، پاراگراف قبل، بعد، انکر، روش]
     */
    protected function exactAnchor(array $sections, array $phrases, string $url): ?array
    {
        foreach ($phrases as $phrase) {
            $pattern = '/(?<![\p{L}\p{N}])'.implode('[\s\x{200c}]+', array_map(fn ($w) => preg_quote($w, '/'), preg_split('/[\s\x{200c}]+/u', $phrase))).'(?![\p{L}\p{N}])/u';

            foreach ($sections as $section) {
                foreach ($this->paragraphs($section['html']) as $paragraph) {
                    $linked = $this->linkInText($paragraph, $pattern, $url);
                    if ($linked !== null) {
                        return [$section, $paragraph, $linked[0], $linked[1], 'exact'];
                    }
                }
            }
        }

        return null;
    }

    /** اولین رخداد الگو در متن پاراگراف (بیرون از تگ‌ها و لینک‌های موجود) لینک می‌شود. @return array{0:string,1:string}|null */
    protected function linkInText(string $paragraph, string $pattern, string $url): ?array
    {
        // تکه‌های داخل <a>…</a> و خود تگ‌ها دست نمی‌خورند؛ فقط متن بینشان جستجو می‌شود
        $parts = preg_split('/(<a\b[^>]*>.*?<\/a>|<[^>]+>)/isu', $paragraph, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 || ! preg_match($pattern, $part, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            [$text, $offset] = $m[0];
            $parts[$i] = substr($part, 0, $offset).'<a href="'.e($url).'">'.$text.'</a>'.substr($part, $offset + strlen($text));

            return [implode('', $parts), $text];
        }

        return null;
    }

    /**
     * وقتی عبارت عیناً در پست نیست: مدل ارزان از چند پاراگراف مرتبط یکی را انتخاب می‌کند و یک جمله‌ی کوتاه
     * با انکر برای آخرش می‌نویسد. کد بررسی می‌کند انکر واقعاً در جمله باشد و جمله تگ/لینک نداشته باشد.
     */
    protected function sentenceAnchor(array $sections, Article $article, string $url, ArticleRefresh $refresh): ?array
    {
        $topicWords = $this->words($article->title.' '.$article->focus_keyword);
        $pool = [];
        foreach ($sections as $section) {
            foreach ($this->paragraphs($section['html']) as $paragraph) {
                if (! str_starts_with(ltrim($paragraph), '<p')) {
                    continue;
                }
                $text = trim(html_entity_decode(strip_tags($paragraph), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (mb_strlen($text) < 80) {
                    continue;
                }
                $pool[] = ['section' => $section, 'html' => $paragraph, 'text' => $text, 'score' => count(array_intersect($topicWords, $this->words($text)))];
            }
        }

        $pool = collect($pool)->filter(fn ($p) => $p['score'] > 0)->sortByDesc('score')->take(self::MAX_AI_PARAGRAPHS)->values();
        if ($pool->isEmpty()) {
            return null;
        }

        $language = ContentLanguage::forSite($article->site);
        $list = $pool->map(fn ($p, $i) => ($i + 1).'. '.mb_substr($p['text'], 0, 600))->implode("\n\n");

        $result = $this->writer->chat(
            model: ChatModelResolver::FREE_API_MODEL,
            system: 'شما ویراستار سئوی یک سایت هستید. مقاله‌ی تازه‌ای روی سایت منتشر شده و باید از یکی از پاراگراف‌های یک پست قدیمی همین سایت به آن لینک داده شود.'
                ."\nمرتبط‌ترین پاراگراف را انتخاب کن (شماره‌اش در paragraph) و یک جمله‌ی کوتاه (حداکثر ۲۵ کلمه)، طبیعی و هم‌لحن با همان پاراگراف بنویس که ادامه‌ی منطقی آن باشد و خواننده را برای جزئیات بیشتر به مقاله‌ی تازه بفرستد."
                ."\nanchor عبارت ۲ تا ۶ کلمه‌ای از همان جمله است که لینک روی آن می‌نشیند؛ باید عیناً داخل sentence باشد. انکر توصیفِ طبیعیِ موضوع مقاله است، نه «اینجا» یا «این مقاله»؛ لازم نیست عین Focus keyword باشد (تکرار عین کلمه‌ی کلیدی در چند پست طبیعی نیست)."
                ."\nجمله باید ادامه‌ی طبیعی همان پاراگراف باشد، نه ارجاع: هرگز «مقاله‌ی جدید/تازه»، «این مقاله»، «مراجعه کنید» یا «بخوانید» ننویس؛ خواننده نباید بفهمد این جمله بعداً اضافه شده."
                ."\nبدون تبلیغ، بدون علامت نقل‌قول، بدون لینک یا HTML. اگر هیچ پاراگرافی واقعاً مرتبط نیست، paragraph را 0 بگذار.",
            user: "New article title: {$article->title}\nFocus keyword: {$article->focus_keyword}\n\nParagraphs of the old post:\n{$list}",
            schemaName: 'inbound_link',
            schema: [
                'type' => 'object',
                'properties' => [
                    'paragraph' => ['type' => 'integer'],
                    'sentence' => ['type' => 'string'],
                    'anchor' => ['type' => 'string'],
                ],
                'required' => ['paragraph', 'sentence', 'anchor'],
                'additionalProperties' => false,
            ],
            temperature: 0.4,
            maxTokens: 300,
            language: $language,
            usageMetadata: ['article_refresh_id' => $refresh->id],
        );

        $pick = $pool->get(((int) ($result['paragraph'] ?? 0)) - 1);
        $sentence = trim((string) ($result['sentence'] ?? ''));
        $anchor = trim((string) ($result['anchor'] ?? ''));

        if (! $pick || $sentence === '' || $anchor === '' || ! str_contains($sentence, $anchor)
            || preg_match('/[<>\[\]]|https?:/u', $sentence) || mb_strlen($sentence) > 220 || count(preg_split('/\s+/u', $anchor)) > 7
            // «به مقاله‌ی جدید مراجعه کنید» نشان می‌دهد جمله بعداً چسبانده شده
            || preg_match('/مقاله[\s\x{200c}ی]*(جدید|تازه)|این مقاله|مراجعه کنید/u', $sentence)) {
            return null;
        }

        $linkedSentence = str_replace($anchor, '<a href="'.e($url).'">'.e($anchor).'</a>', e($sentence));
        $newParagraph = (string) preg_replace('/<\/p>\s*$/i', ' '.$linkedSentence.'</p>', $pick['html'], 1);

        return $newParagraph === $pick['html'] ? null : [$pick['section'], $pick['html'], $newParagraph, $anchor, 'sentence'];
    }

    /** پاراگراف‌ها و آیتم‌های فهرست یک بخش (تیترها و بلوک‌های دیگر نه). @return array<int, string> */
    protected function paragraphs(string $html): array
    {
        preg_match_all('/<(p|li)\b[^>]*>.*?<\/\1>/isu', $html, $m);

        return array_values(array_filter($m[0], fn ($p) => ! preg_match('/<(p|li)\b[^>]*>.*<(p|li)\b/isu', $p)));
    }

    protected function replaceOnce(string $html, string $old, string $new): string
    {
        $pos = strpos($html, $old);

        return $pos === false ? $html : substr_replace($html, $new, $pos, strlen($old));
    }

    protected function alreadyLinks(string $content, string $url): bool
    {
        $hash = PageUrl::hash($url);
        preg_match_all('/<a\b[^>]*href=["\']([^"\']+)["\']/i', $content, $m);

        return collect($m[1])->contains(fn ($href) => PageUrl::hash(html_entity_decode($href)) === $hash);
    }

    /** @return array<int, string> */
    protected function words(string $text): array
    {
        $text = strtr(mb_strtolower($text), ['ي' => 'ی', 'ك' => 'ک', "\u{200c}" => ' ', 'ۀ' => 'ه']);

        return array_values(array_unique(array_filter(
            explode(' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)),
            fn ($w) => mb_strlen($w) >= 3,
        )));
    }
}
