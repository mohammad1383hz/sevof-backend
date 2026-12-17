<?php

namespace App\Services\AI;

use App\Models\Site;
use App\Services\AI\Concerns\UsesGapgptApiKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * دو کار ارزان AI برای تشخیص موضوع تکراری (پشت TopicHistory):
 * - بردار معنایی عنوان: هر متن فقط یک بار ساخته و در title_embeddings نگه داشته می‌شود
 * - داوری مدل سبک فقط روی چند عنوانِ نزدیکِ هر ایده، نه روی همه‌ی مقاله‌های سایت
 *
 * هر خطایی (کلید، شبکه، جدول) فقط لاگ می‌شود و نتیجه خالی/null برمی‌گردد تا تولید ایده متوقف نشود.
 */
class TopicMatcher
{
    use RecordsTokenUsage;
    use UsesGapgptApiKey;

    // روی عنوان‌های فارسی small تکرار واقعی را پایین‌تر از موضوع هم‌خانواده رتبه می‌داد؛ large درست‌تر است و هزار عنوان کمتر از یک سنت
    public const EMBEDDING_MODEL = 'text-embedding-3-large';

    public const EMBEDDING_DIMENSIONS = 256;

    public const JUDGE_MODEL = 'gpt-4o-mini';

    protected const EMBEDDING_BATCH = 500;

    /** @var array<string, array<int, float>> بردارهای همین درخواست، تا یک عنوان دو بار از دیتابیس خوانده نشود */
    protected array $memo = [];

    /**
     * @param  array<int, string>  $texts
     * @return array<string, array<int, float>> متن => بردار (طول ۱)؛ متنی که بردار نگرفت در خروجی نیست
     */
    public function vectors(array $texts): array
    {
        $texts = array_values(array_unique(array_filter(array_map(fn ($t) => trim((string) $t), $texts), fn ($t) => $t !== '')));
        $missing = array_values(array_filter($texts, fn ($t) => ! isset($this->memo[$t])));

        try {
            $byHash = [];
            foreach ($missing as $text) {
                $byHash[$this->hash($text)] = $text;
            }

            foreach (array_chunk(array_keys($byHash), 1000) as $hashes) {
                foreach (DB::table('title_embeddings')->whereIn('hash', $hashes)->pluck('vector', 'hash') as $hash => $packed) {
                    $this->memo[$byHash[$hash]] = array_values(unpack('g*', base64_decode($packed)));
                    unset($byHash[$hash]);
                }
            }

            foreach (array_chunk($byHash, self::EMBEDDING_BATCH, true) as $chunk) {
                $created = $this->embed(array_values($chunk));

                if ($created === null) {
                    break; // سرویس در دسترس نیست؛ بقیه فقط با مقایسه‌ی متنی سنجیده می‌شوند
                }

                $rows = [];
                foreach (array_keys($chunk) as $i => $hash) {
                    $this->memo[$chunk[$hash]] = $created[$i];
                    $rows[] = ['hash' => $hash, 'vector' => base64_encode(pack('g*', ...$created[$i])), 'created_at' => now()];
                }

                DB::table('title_embeddings')->insertOrIgnore($rows);
            }
        } catch (Throwable $e) {
            Log::warning('TopicMatcher: embeddings unavailable, lexical check only', ['error' => $e->getMessage()]);
        }

        return array_intersect_key($this->memo, array_flip($texts));
    }

    public static function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        foreach ($a as $i => $x) {
            $dot += $x * ($b[$i] ?? 0.0);
        }

        return $dot; // بردارهای OpenAI طول ۱ دارند
    }

    /**
     * برای هر عنوان تازه: آیا یکی از عنوان‌های نزدیکش همان سؤال جستجو را جواب داده؟ اگر بله، در همین درخواست
     * یک زاویه‌ی تازه روی همان موضوع پیشنهاد می‌شود تا ایده دور ریخته نشود. یک درخواست برای کل دسته.
     * known = true یعنی تکراری بودنش (متنی) قطعی است و فقط بازنویسی لازم دارد.
     *
     * @param  array<int, array{title: string, candidates: array<int, string>, known?: bool}>  $items
     * @return array<int, false|array{title: string, meta_description: string}>|null کلید همان کلید $items؛
     *         false = تکراری نیست، آرایه = تکراری با بازنویسی (title خالی یعنی بازنویسی نشد)؛ null یعنی داوری انجام نشد
     */
    public function sameTopic(array $items, ?Site $billTo = null): ?array
    {
        if ($items === []) {
            return [];
        }

        $keys = array_keys($items);
        $lines = [];
        foreach ($keys as $n => $key) {
            $lines[] = "NEW {$n}".(! empty($items[$key]['known']) ? ' (known duplicate, rewrite it)' : '').": {$items[$key]['title']}";
            foreach ($items[$key]['candidates'] as $candidate) {
                $lines[] = "  - {$candidate}";
            }
        }

        try {
            $response = $this->callGapgptChat([
                'model' => self::JUDGE_MODEL,
                'temperature' => 0,
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'name' => 'duplicate_topics',
                        'strict' => true,
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'results' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'new' => ['type' => 'integer'],
                                            'duplicate' => ['type' => 'boolean'],
                                            'title' => ['type' => 'string'],
                                            'meta_description' => ['type' => 'string'],
                                        ],
                                        'required' => ['new', 'duplicate', 'title', 'meta_description'],
                                        'additionalProperties' => false,
                                    ],
                                ],
                            ],
                            'required' => ['results'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'messages' => [
                    ['role' => 'system', 'content' => $this->judgePrompt()],
                    ['role' => 'user', 'content' => implode("\n", $lines)],
                ],
            ], 30);
        } catch (Throwable $e) {
            Log::warning('TopicMatcher: duplicate judge failed', ['error' => $e->getMessage()]);

            return null;
        }

        $parsed = $response->successful() ? json_decode((string) $response->json('choices.0.message.content'), true) : null;

        if (! is_array($parsed['results'] ?? null)) {
            Log::warning('TopicMatcher: duplicate judge returned nothing usable', ['status' => $response->status()]);

            return null;
        }

        if ($billTo?->user && ($usage = $response->json('usage'))) {
            $this->recordAiTokenUsage(user: $billTo->user, serviceName: 'ai.idea_duplicate_check', usage: $usage, model: self::JUDGE_MODEL);
        }

        $result = array_fill_keys($keys, false);
        foreach ($parsed['results'] as $row) {
            $key = $keys[$row['new'] ?? -1] ?? null;

            if ($key !== null && (! empty($row['duplicate']) || ! empty($items[$key]['known']))) {
                $title = trim((string) ($row['title'] ?? ''));
                // مدل گاهی برچسب ورودی «(known duplicate, rewrite it)» را به‌جای عنوان تازه برمی‌گرداند: یعنی بازنویسی نشد
                if (preg_match('/duplicate|rewrite|^\(/i', $title)) {
                    $title = '';
                }
                $result[$key] = ['title' => $title, 'meta_description' => $title === '' ? '' : trim((string) ($row['meta_description'] ?? ''))];
            }
        }

        return $result;
    }

    /**
     * ویراستار دستوری عنوان‌ها: ردیف کلمه‌ی کلیدی («جارو برقی تعمیر قیمت») را به عبارت جستجوی درست
     * («قیمت تعمیر جارو برقی») تبدیل می‌کند؛ عنوانی که درست‌شدنی نیست رشته‌ی خالی می‌گیرد.
     *
     * @param  array<int, string>  $titles
     * @return array<int, string>|null کلید همان کلید $titles؛ null یعنی ویرایش انجام نشد
     */
    public function fixTitles(array $titles, ?Site $billTo = null): ?array
    {
        if ($titles === []) {
            return [];
        }

        $keys = array_keys($titles);
        $lines = array_map(fn ($n, $key) => "{$n}: {$titles[$key]}", array_keys($keys), $keys);

        try {
            $response = $this->callGapgptChat([
                'model' => self::JUDGE_MODEL,
                'temperature' => 0,
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'name' => 'title_grammar',
                        'strict' => true,
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'results' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'n' => ['type' => 'integer'],
                                            'title' => ['type' => 'string'],
                                        ],
                                        'required' => ['n', 'title'],
                                        'additionalProperties' => false,
                                    ],
                                ],
                            ],
                            'required' => ['results'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'messages' => [
                    ['role' => 'system', 'content' => $this->grammarPrompt()],
                    ['role' => 'user', 'content' => implode("\n", $lines)],
                ],
            ], 30);
        } catch (Throwable $e) {
            Log::warning('TopicMatcher: title grammar check failed', ['error' => $e->getMessage()]);

            return null;
        }

        $parsed = $response->successful() ? json_decode((string) $response->json('choices.0.message.content'), true) : null;

        if (! is_array($parsed['results'] ?? null)) {
            Log::warning('TopicMatcher: title grammar check returned nothing usable', ['status' => $response->status()]);

            return null;
        }

        if ($billTo?->user && ($usage = $response->json('usage'))) {
            $this->recordAiTokenUsage(user: $billTo->user, serviceName: 'ai.idea_title_grammar', usage: $usage, model: self::JUDGE_MODEL);
        }

        $result = $titles; // عنوانی که در پاسخ نیامد دست نمی‌خورد
        foreach ($parsed['results'] as $row) {
            if (isset($keys[$row['n'] ?? -1])) {
                $result[$keys[$row['n']]] = trim((string) ($row['title'] ?? ''));
            }
        }

        return $result;
    }

    /**
     * آیا موضوع هر ایده واقعاً به کار همین کسب‌وکار می‌آید؟ سرچ کنسول و پیشنهادهای گوگل فقط ثابت می‌کنند
     * «این را جستجو می‌کنند»، نه «جستجوکننده‌اش مشتری این سایت است»؛ موضوعِ مکان/سازمانِ شخص دیگر
     * (مسجد، بیمارستان، اداره) هم بدون جعل واقعیت نوشتنی نیست. یک درخواست برای کل دسته.
     *
     * @param  array<int, string>  $titles  عنوان هر ایده (و اگر بود، عبارت جستجویش)
     * @return array<int, bool>|null  کلید همان کلید $titles؛ null یعنی داوری انجام نشد (همه می‌مانند)
     */
    public function servesBusiness(array $titles, string $business, ?Site $billTo = null): ?array
    {
        if ($titles === []) {
            return [];
        }

        $keys = array_keys($titles);
        $lines = ['BUSINESS:', $business, '', 'ARTICLES:'];
        foreach ($keys as $n => $key) {
            $lines[] = "{$n}: {$titles[$key]}";
        }

        try {
            $response = $this->callGapgptChat([
                'model' => self::JUDGE_MODEL,
                'temperature' => 0,
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'name' => 'topic_relevance',
                        'strict' => true,
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'results' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'n' => ['type' => 'integer'],
                                            'keep' => ['type' => 'boolean'],
                                            'why' => ['type' => 'string'],
                                        ],
                                        'required' => ['n', 'keep', 'why'],
                                        'additionalProperties' => false,
                                    ],
                                ],
                            ],
                            'required' => ['results'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'messages' => [
                    ['role' => 'system', 'content' => $this->relevancePrompt()],
                    ['role' => 'user', 'content' => implode("\n", $lines)],
                ],
            ], 30);
        } catch (Throwable $e) {
            Log::warning('TopicMatcher: business relevance check failed', ['error' => $e->getMessage()]);

            return null;
        }

        $parsed = $response->successful() ? json_decode((string) $response->json('choices.0.message.content'), true) : null;

        if (! is_array($parsed['results'] ?? null)) {
            Log::warning('TopicMatcher: business relevance check returned nothing usable', ['status' => $response->status()]);

            return null;
        }

        if ($billTo?->user && ($usage = $response->json('usage'))) {
            $this->recordAiTokenUsage(user: $billTo->user, serviceName: 'ai.idea_business_relevance', usage: $usage, model: self::JUDGE_MODEL);
        }

        $result = array_fill_keys($keys, true); // ایده‌ای که در پاسخ نیامد حذف نمی‌شود
        foreach ($parsed['results'] as $row) {
            if (isset($keys[$row['n'] ?? -1]) && array_key_exists('keep', $row)) {
                $result[$keys[$row['n']]] = (bool) $row['keep'];
                if (! $row['keep']) {
                    Log::info('TopicMatcher: topic does not serve this business', ['title' => $titles[$keys[$row['n']]], 'why' => (string) ($row['why'] ?? '')]);
                }
            }
        }

        return $result;
    }

    /** @return array<int, array<int, float>>|null */
    protected function embed(array $texts): ?array
    {
        $response = $this->callGapgptChat([
            'model' => self::EMBEDDING_MODEL,
            'dimensions' => self::EMBEDDING_DIMENSIONS,
            'input' => $texts,
        ], 60, '/embeddings');

        $data = $response->successful()
            ? collect($response->json('data'))->sortBy('index')->pluck('embedding')->values()->all()
            : [];

        if (count($data) !== count($texts)) {
            Log::warning('TopicMatcher: embedding request failed', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);

            return null;
        }

        return $data;
    }

    protected function hash(string $text): string
    {
        return sha1(self::EMBEDDING_MODEL.'|'.self::EMBEDDING_DIMENSIONS.'|'.$text);
    }

    protected function grammarPrompt(): string
    {
        return <<<'PROMPT'
You are a strict native-speaker editor of blog titles (most are Persian). Each line is "n: title".
A title must be a grammatically correct phrase in its own language that a real person would actually type into Google: correct word order, correct ezafe chain, and the connectors a native writer uses (برای، با، در، و). It must read naturally out loud.
Keyword salad is wrong: words of a search keyword stacked without grammar, or an intent word (قیمت، هزینه، آموزش، مقایسه، بهترین، روش، تعمیر، خرید...) put after the subject instead of where Persian grammar puts it.
Wrong → right examples:
- «جارو برقی تعمیر قیمت» → «قیمت تعمیر جارو برقی»
- «لباسشویی سامسونگ ارور آموزش رفع» → «آموزش رفع ارور لباسشویی سامسونگ»
- «تولید محتوا هوش مصنوعی آموزش مبتدی» → «آموزش تولید محتوا با هوش مصنوعی برای مبتدی‌ها»
- «یخچال صدا علت» → «علت صدای یخچال»
For each title return:
- the same title, unchanged, if it is already correct and natural;
- otherwise the corrected title: same meaning and same key words, only reordered and with the needed connectors or ezafe forms; never add a new topic, number, brand or claim; no question mark, colon or dash added;
- an empty string if the words make no sense as something a person would search and cannot be fixed by reordering.
Return one result per n.
PROMPT;
    }

    protected function relevancePrompt(): string
    {
        return <<<'PROMPT'
You decide whether a proposed blog article belongs on one specific business website. You get the business (what it sells or does), then one line per proposed article: "n: title", sometimes with the Google search it targets.
A real search volume is NOT a reason to keep an article: the question is only whether the reader of that article could become a customer of THIS business and whether the article can be written truthfully.
keep = false if any of these is true:
- The subject is not what this business sells or does, so its reader will never buy from it. The search may look related only because of a shared word, a shared city, or because the site happens to appear in Google for it.
- The article is about a place, building, organization, institution, person or event belonging to someone else (a mosque, hospital, school, government office, park, another company...) that this business does not own or run: where it is, how to get there, its address, phone number, opening hours, history or a tour of it.
- Writing it truthfully needs facts nobody gave the writer: an exact address, another company's prices, a timetable, a phone number, local details that would have to be invented.
- It is about the business's own ordering, shop or contact pages rather than a topic (that belongs on a service page, not an article).
keep = true for what a customer of this business searches before or while buying or using its service or product: how to choose, comparisons, types, prices and cost factors of what THIS business offers, how-to and preparation, common mistakes, care and usage, rules and standards of this field, and local searches about this business's own service in its city (for example "the cost of this service in Mashhad").
When unsure, keep = true. why = a few words in English, for the log.
Return one result per n.
PROMPT;
    }

    protected function judgePrompt(): string
    {
        return <<<'PROMPT'
You check whether a proposed blog article would duplicate an article the website already has.
For each NEW title you get the site's closest existing titles (lines starting with "-").
duplicate = true only if one existing article already answers the same search question about the same subject, so a reader who found it would not need the new one. Rewording, synonyms, question vs statement form, list counts ("7 reasons"), or generic additions ("guide", "causes and solutions", "complete") do NOT make a topic new.
duplicate = false when the new title targets a different problem, symptom, part, product/brand/model, audience, or a clearly different step. A specific symptom or sub-question (e.g. "white spots on glasses", "bad smell") is new unless an existing title names that same specific thing; a broad existing title does not cover it.
Example: "dishwasher won't turn on" and "dishwasher doesn't clean the dishes" are different; "why dishes stay dirty in the dishwasher" and "reasons the dishwasher doesn't clean dishes" are the same.
When unsure, answer false. A NEW marked "(known duplicate, rewrite it)" is always duplicate = true.
For every duplicate, rewrite it instead of discarding it: title = a new title about the same subject (same product, brand, entity and language) that answers a different, more specific search question real people type into Google, which none of the listed existing titles and none of the other NEW titles answers. Natural and grammatical, at most 60 characters, no colon. meta_description = a fitting meta description for that new title, at most 160 characters, same language.
If not duplicate, title and meta_description are empty strings.
Return one result per NEW number.
PROMPT;
    }
}
