<?php

namespace App\Services\Research;

use App\Exceptions\JustSerpNoActiveKeysException;
use App\Models\EntityKeyword;
use App\Models\Site;
use App\Services\AI\Concerns\UsesGapgptApiKey;
use App\Services\AI\RecordsTokenUsage;
use App\Services\JustSerpApiClient;
use App\Support\ContentLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class EntityKeywordSuggestionService
{
    use RecordsTokenUsage, UsesGapgptApiKey;

    public function __construct(
        protected KwscraperServicePy $kwscraperService,
        protected JustSerpApiClient $justSerpApiClient
    ) {
    }

    /**
     * اجرای فرایند اصلی: دریافت پیشنهادات خام و نرمال‌سازی آن‌ها با AI
     */
    public function generate(Site $site, ?string $selectedName = null, ?string $selectedScope = null, bool $onlyMissing = false): array
    {
        Log::info("=== Start Job for Site ID: {$site->id} ({$site->domain}) ===");

        $entities = $this->buildTargetEntities($site, $selectedName, $selectedScope);

        Log::info("Entities count for site {$site->id}: " . count($entities));

        if (empty($entities)) {
            Log::warning("No entities found for site_id={$site->id}. Aborting JustSerpAPI call.");
            return [];
        }

        if ($onlyMissing) {
            // کلمه‌ی دستی کاربر جای تحقیق خودکار آن دسته را نمی‌گیرد
            $have = EntityKeyword::where('site_id', $site->id)->where('is_manual', false)->distinct()->pluck('entity_name')
                ->map(fn ($name) => mb_strtolower(trim((string) $name)))->all();

            $entities = array_values(array_filter($entities, fn ($entity) => ! in_array(
                mb_strtolower(trim((string) (is_object($entity) ? ($entity->name ?? $entity->title ?? '') : ($entity['name'] ?? $entity['title'] ?? '')))),
                $have,
                true,
            )));

            if ($entities === []) {
                return [];
            }
        }

        $language = ContentLanguage::forSite($site);

        $rawSuggestionsByEntity = [];
        $descriptions = [];

        foreach ($entities as $entity) {
            $entity = (array) $entity;
            $scope = $entity['scope'] ?? 'core';
            $name = $entity['name'] ?? $entity['title'] ?? null;

            if (! $name) {
                continue;
            }

            $key = "{$scope}|{$name}";
            $descriptions[$key] = trim((string) ($entity['description'] ?? ''));

            // نام زیردسته‌ها/محصولات همان دسته (مثل «دستکش نیتریل») جست‌وجوهای واقعیِ مرتبط را می‌آورد.
            $linkTitles = collect($entity['links'] ?? [])->sortByDesc('priority')->pluck('title')
                ->map(fn ($q) => trim((string) $q))
                ->filter(fn ($q) => $q !== '' && $q !== trim($name))
                ->unique();
            // اسم تک‌کلمه‌ای دسته (مثل «معاینه») در گوگل معنای دیگری می‌گیرد («معاینه فنی خودرو»)؛ وقتی زیردسته دارد، خودش جست‌وجو نمی‌شود
            $singleWord = count(preg_split('/\s+/u', trim($name))) === 1;
            $queries = ($singleWord && $linkTitles->isNotEmpty() ? $linkTitles : collect([$name])->merge($linkTitles))->take(3);

            $merged = [];
            foreach ($queries as $query) {
                Log::info("JustSerpAPI: Requesting query -> [{$query}]");

                foreach ($this->fetchAutocomplete($query, $language) as $s) {
                    $value = trim((string) ($s['value'] ?? ''));
                    if ($value !== '' && ($merged[$value]['relevance'] ?? -1) < (int) ($s['relevance'] ?? 0)) {
                        $merged[$value] = ['value' => $value, 'relevance' => (int) ($s['relevance'] ?? 0)];
                    }
                }
            }

            $rawSuggestionsByEntity[$key] = array_values($merged);
        }

        Log::info("=== Starting AI Normalization (GapGPT) ===");

        return $this->normalizeWithAI($rawSuggestionsByEntity, $site, $descriptions);
    }

    /**
     * کلمات کلیدی Entityهایی را که هنوز هیچ کلمه‌ای ندارند می‌گیرد و ذخیره می‌کند؛ کلمات بقیه‌ی Entityها دست نمی‌خورد.
     * (قبلاً اگر اولین بار فقط برای یک Entity گرفته می‌شد، بقیه‌ی دسته‌بندی‌ها هیچ‌وقت کلمه‌ی کلیدی نمی‌گرفتند.)
     */
    public function fillMissing(Site $site, ?string $selectedName = null, ?string $selectedScope = null): void
    {
        $keywords = $this->generate($site, $selectedName, $selectedScope, onlyMissing: true);

        DB::transaction(function () use ($site, $keywords) {
            foreach ($keywords as $keyword) {
                if (empty($keyword['base_keyword'])) {
                    continue;
                }

                EntityKeyword::create([
                    'site_id' => $site->id,
                    'entity_scope' => $keyword['entity_scope'],
                    'entity_name' => $keyword['entity_name'],
                    'base_keyword' => $keyword['base_keyword'],
                    'total_relevance' => $keyword['total_relevance'] ?? 0,
                    'source_variants' => $keyword['source_variants'] ?? [],
                ]);
            }
        });
    }

    /**
     * استخراج انتیتی‌ها از رابطه entity() موجود روی مدل Site
     */
    public function buildTargetEntities(Site $site, ?string $selectedName = null, ?string $selectedScope = null): array
    {
        if (! $site->relationLoaded('entity')) {
            $site->load('entity');
        }

        $websiteEntity = $site->ensureEntity();

        if (! $websiteEntity) {
            Log::warning("WebsiteEntity relation is null for site_id={$site->id}");
            return [];
        }

        if (! empty($websiteEntity->entities)) {
            $entities = is_array($websiteEntity->entities)
                ? $websiteEntity->entities
                : json_decode($websiteEntity->entities, true) ?? [];

            return $this->filterSelectedEntity($entities, $selectedName, $selectedScope);
        }

        if (! empty($websiteEntity->core_entities)) {
            $entities = is_array($websiteEntity->core_entities)
                ? $websiteEntity->core_entities
                : json_decode($websiteEntity->core_entities, true) ?? [];

            if (! empty($websiteEntity->primary_entity['name'])) {
                array_unshift($entities, array_merge($websiteEntity->primary_entity, ['scope' => 'primary']));
            }

            return $this->filterSelectedEntity($entities, $selectedName, $selectedScope);
        }

        if (! empty($websiteEntity->target_entities)) {
            $entities = is_array($websiteEntity->target_entities)
                ? $websiteEntity->target_entities
                : json_decode($websiteEntity->target_entities, true) ?? [];

            return $this->filterSelectedEntity($entities, $selectedName, $selectedScope);
        }

        $aiData = $websiteEntity->ai_response ?? $site->ai_response ?? [];
        if (! empty($aiData['entities'])) {
            return $this->filterSelectedEntity($aiData['entities'], $selectedName, $selectedScope);
        }
        if (! empty($aiData['core_entities'])) {
            return $this->filterSelectedEntity($aiData['core_entities'], $selectedName, $selectedScope);
        }

        return [];
    }

    protected function filterSelectedEntity(array $entities, ?string $selectedName, ?string $selectedScope): array
    {
        if ($selectedName === null || trim($selectedName) === '') {
            return $entities;
        }

        $selectedName = mb_strtolower(trim($selectedName));

        $filtered = array_values(array_filter($entities, static function (array $entity) use ($selectedName, $selectedScope): bool {
            $name = mb_strtolower(trim((string) ($entity['name'] ?? $entity['title'] ?? '')));
            $scope = $entity['scope'] ?? null;

            return $name === $selectedName && ($selectedScope === null || $scope === null || $scope === $selectedScope);
        }));

        if ($selectedScope !== null) {
            $filtered = array_map(static function (array $entity) use ($selectedScope): array {
                $entity['scope'] = $entity['scope'] ?? $selectedScope;
                return $entity;
            }, $filtered);
        }

        return $filtered;
    }

    /**
     * دریافت پیشنهادات Google Autocomplete برای یک کوئری.
     *
     * اولویت اول: اسکریپت پایتون (Kwscraper) — محلی، بدون هزینه‌ی API.
     * اگر پایتون به هر دلیلی (exception، exit code غیر صفر، JSON نامعتبر،
     * یا خروجی کاملاً خالی) جواب سالم نداد → fallback کامل به JustSerpAPI
     * (از طریق JustSerpApiClient مرکزی) با همان منطق قبلی (چرخش بین کلیدها،
     * غیرفعال‌سازی کلید در صورت اتمام اعتبار).
     */
    public function fetchAutocomplete(string $query, string $language = ContentLanguage::DEFAULT): array
    {
        $pythonResult = $this->fetchAutocompleteViaPython($query, $language);

        // نتیجه‌ی خالی یعنی گوگل جواب داده ولی پیشنهادی ندارد؛ API پولی هم همان را برمی‌گرداند، پس fallback نمی‌کنیم.
        if ($pythonResult !== null) {
            Log::info('[Kwscraper] ' . count($pythonResult) . " کلمه برای [{$query}] از پایتون دریافت شد.");
            return $pythonResult;
        }

        Log::warning("[Kwscraper] پایتون با خطا مواجه شد برای [{$query}] — سوییچ به JustSerpAPI.");

        return $this->fetchAutocompleteViaJustSerp($query, $language);
    }

    /**
     * تلاش برای دریافت پیشنهادات از طریق اسکریپت پایتون.
     * خروجی را دقیقاً به شکل [ ['value' => ..., 'relevance' => ...], ... ]
     * برمی‌گرداند تا با prompt سازی AI سازگار بماند.
     *
     * @return array<int, array{value: string, relevance: int}>|null  null یعنی شکست کامل
     */
    protected function fetchAutocompleteViaPython(string $query, string $language = ContentLanguage::DEFAULT): ?array
    {
        try {
            $keywords = $this->kwscraperService->suggest($query, [
                'lang'    => $language,
                'country' => ContentLanguage::country($language),
            ]);
        } catch (Throwable $e) {
            Log::error("[Kwscraper] Exception for [{$query}]: " . $e->getMessage());
            return null;
        }

        if (! is_array($keywords)) {
            return null;
        }

        $total = count($keywords);

        return array_values(array_map(
            static fn (string $kw, int $i): array => ['value' => $kw, 'relevance' => $total - $i],
            $keywords,
            array_keys($keywords)
        ));
    }

    /**
     * دریافت پیشنهادات Google Autocomplete از JustSerpAPI (fallback)
     * از طریق سرویس مرکزی JustSerpApiClient — دیگر هیچ فراخوانی مستقیم
     * Http:: یا دسترسی به جدول justserp_keys در این کلاس وجود ندارد؛
     * تمام آن منطق در JustSerpApiClient::autocomplete() متمرکز شده است.
     */
    protected function fetchAutocompleteViaJustSerp(string $query, string $language = ContentLanguage::DEFAULT): array
    {
        try {
            return $this->justSerpApiClient->autocomplete($query, [
                'language' => $language,
                'country' => ContentLanguage::country($language),
            ]);
        } catch (JustSerpNoActiveKeysException $e) {
            // این خطای پیکربندی است (هیچ کلید فعالی در سیستم نیست)، نه
            // شکست موقتی یک کوئری خاص. مطابق رفتار قبلی (قبل از تجمیع در
            // JustSerpApiClient)، این حالت باید کل job را متوقف کند، نه
            // اینکه به‌شکل خاموش تبدیل به [] شود و AI را با ورودی خالی
            // صدا بزنیم.
            Log::error("JustSerpAPI error");
            throw $e;
        } catch (Throwable $e) {
            // همه‌ی کلیدهای فعال برای این کوئری خاص امتحان و رد شدند
            // (یا خطای شبکه‌ای موقتی رخ داد) — همان‌طور که در پیاده‌سازی
            // قبلی بود، این حالت silent است و فقط [] برمی‌گردد تا سایر
            // انتیتی‌ها/کوئری‌ها پردازش خودشان را ادامه دهند.
            Log::error("JustSerpAPI Exception for [{$query}]: " . $e->getMessage());
            return [];
        }
    }

    /**
     * ارسال داده‌های خام به OpenAI جهت ادغام لوکیشن‌ها و حذف کلمات بی‌ربط
     */
    protected function normalizeWithAI(array $rawSuggestionsByEntity, Site $site, array $descriptions = []): array
    {
        // gpt-5.4-nano ignored the "only meanings related to the site" rule (car inspection keywords for a medical shop)
        $model = 'gpt-5.4-mini';

        $userContent = $this->buildUserContent($rawSuggestionsByEntity, $site, $descriptions);
        $systemPrompt = ContentLanguage::localize($this->systemPrompt($site), ContentLanguage::forSite($site));

        Log::info("AI Request Specs:", [
            'model' => $model,
        ]);

        try {
            $response = $this->callGapgptChat([
                'model' => $model,
                // 'temperature' => 0.1,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userContent],
                ],
            ], 120);

            Log::info("GapGPT/OpenAI RAW Response:", [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            if (! $response->successful()) {
                Log::error("GapGPT Error Status: {$response->status()}");
                throw new RuntimeException('The AI failed to respond.');
            }

            $content = $response->json('choices.0.message.content');

            $usage = $response->json('usage');
            if ($usage && $site->user) {
                $this->recordAiTokenUsage(
                    user: $site->user,
                    serviceName: 'ai.keyword_normalization',
                    usage: $usage,
                    model: $model,
                );
            }

            $data = json_decode($content, true);

            return $this->keepSiteLanguage((array) ($data['keywords'] ?? []), ContentLanguage::forSite($site));

        } catch (Throwable $e) {
            Log::error("GapGPT Exception: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * کلمه‌ی کلیدی باید به زبان خود سایت باشد: سایت فارسی/عربی فقط عبارت با حروف همان خط،
     * سایت انگلیسی (و بقیه) فقط عبارت بدون حروف فارسی/عربی. عبارت‌های زبان دیگر کنار گذاشته می‌شوند.
     */
    protected function keepSiteLanguage(array $keywords, string $language): array
    {
        $arabicScript = in_array($language, ['fa', 'ar', 'ur', 'ps', 'ku'], true);

        return array_values(array_filter($keywords, function ($keyword) use ($arabicScript, $language) {
            $text = is_array($keyword) ? (string) ($keyword['base_keyword'] ?? '') : '';
            $matches = $text !== '' && (bool) preg_match('/\p{Arabic}/u', $text) === $arabicScript;

            if (! $matches) {
                Log::info('EntityKeywordSuggestion: keyword dropped (not in site language)', [
                    'language' => $language,
                    'keyword' => $text,
                ]);
            }

            return $matches;
        }));
    }

    protected function buildUserContent(array $rawSuggestionsByEntity, Site $site, array $descriptions = []): string
    {
        $lines = [];
        $lines[] = "دامنه وب‌سایت: {$site->domain}";
        $lines[] = 'حوزه‌ی کاری سایت: '.$this->siteContext($site);
        $lines[] = "---";

        foreach ($rawSuggestionsByEntity as $key => $suggestions) {
            [$scope, $name] = explode('|', $key, 2);

            $lines[] = "### Entity (scope={$scope}, name={$name})";
            if (! empty($descriptions[$key])) {
                $lines[] = "توضیح این Entity در همین سایت: {$descriptions[$key]}";
            }

            if (empty($suggestions)) {
                $lines[] = '(هیچ پیشنهادی برنگشت)';
                $lines[] = '';
                continue;
            }

            foreach ($suggestions as $s) {
                $value = $s['value'] ?? '';
                $relevance = $s['relevance'] ?? 0;
                $lines[] = "- {$value} (relevance: {$relevance})";
            }

            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /** خلاصه‌ی تحلیل سایت، و اگر خالی بود حوزه‌ی کاری (niche) که کاربر وارد کرده. */
    protected function siteContext(Site $site): string
    {
        $parts = array_filter([trim((string) ($site->entity?->summary ?? $site->summary ?? '')), trim((string) $site->niche)]);

        return $parts === [] ? 'مشخص نشده است.' : implode(' — ', array_unique($parts));
    }

    protected function systemPrompt(Site $site): string
    {
        $domain = $site->domain ?? 'سایت مشتری';
        $summary = $this->siteContext($site);

        return <<<PROMPT
شما یک متخصص حرفه‌ای سئو هستید. وظیفه شما پاکسازی خروجی Google Autocomplete برای وب‌سایت زیر است:
- دامنه: {$domain}
- حوزه فعالیت: {$summary}

قوانین پالایش:
۰. (مهم‌ترین قانون) فقط عبارت‌هایی بمانند که جست‌وجوکننده‌شان دقیقاً دنبال همان چیزی است که این سایت می‌فروشد یا ارائه می‌دهد، با همان معنا. اسم کوتاه یک دسته در گوگل اغلب معنای دیگری هم دارد؛ آن معنا را کاملاً حذف کن. مثال: برای فروشگاه لوازم پزشکی، دسته‌ی «معاینه» یعنی دستکش و ابزار معاینه، پس «معاینه فنی خودرو» و «معاینه چشم» حذف می‌شوند؛ دسته‌ی «تزریقات» یعنی سرنگ و آنژیوکت، پس «تزریقات در منزل» (خدمت پرستاری، نه محصول) حذف می‌شود. توضیح هر Entity در ورودی ملاک معنای درست است.
۱. تمام نام‌های شهر/استان/منطقه را ۱۰۰٪ در یک عبارت پایه (بدون شهر) ادغام کن و total_relevance آن‌ها را جمع بزن.
۲. عبارات مربوط به حل جدول، دیکشنری/ترجمه انگلیسی، استخدام و عکس/فیلم را کاملاً حذف کن.
۳. برندهای رقیب و پلتفرم‌ها (دیوار، شیپور و...) را حذف کن.
۴. زبان: base_keyword و source_variants فقط به زبان فارسی (زبان خود سایت) باشند؛ عبارت‌هایی که به زبان دیگری (مثلاً انگلیسی با حروف لاتین) هستند را حذف کن و ترجمه نکن. entity_name را دقیقاً همان‌طور که در ورودی آمده بنویس.
۵. base_keyword باید عیناً یکی از عبارت‌های همان Entity در ورودی باشد (عبارت تازه نساز و ترتیب کلمه‌ها را عوض نکن): مرتبط‌ترین عبارت با کاری که این سایت می‌فروشد، نه صرفاً پرتکرارترین پیشنهاد. اگر برای یک Entity هیچ عبارت مرتبطی نماند، آن Entity را در خروجی نیاور.

مهم: پاسخ شما **اکیداً و فقط** باید یک JSON معتبر با ساختار زیر باشد:
{
  "keywords": [
    {
      "entity_scope": "core",
      "entity_name": "پرستار سالمند",
      "base_keyword": "پرستار سالمند در منزل",
      "total_relevance": 5000,
      "source_variants": ["پرستار سالمند در منزل", "پرستار سالمند در منزل تهران"]
    }
  ]
}
PROMPT;
    }
}
