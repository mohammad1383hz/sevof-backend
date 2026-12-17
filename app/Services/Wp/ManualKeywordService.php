<?php

namespace App\Services\Wp;

use App\Models\EntityKeyword;
use App\Models\Site;
use App\Services\AI\EntitySelectionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * کلمات کلیدی دستیِ صاحب سایت (از افزونه‌ی وردپرس).
 * در همان جدول entity_keywords با is_manual ذخیره می‌شوند تا تحقیق کلمات کلیدی و ساخت ایده هم آن‌ها را ببینند؛
 * Agent برای هر کلمه‌ی استفاده‌نشده (used_at = null) پیش از بقیه یک مقاله می‌نویسد.
 */
class ManualKeywordService
{
    public const MAX_PER_SITE = 300;

    public const MAX_LENGTH = 120;

    public function __construct(private readonly EntitySelectionService $entities) {}

    public function list(Site $site): array
    {
        return [
            'keywords' => EntityKeyword::where('site_id', $site->id)
                ->where('is_manual', true)
                ->orderByDesc('id')
                ->get()
                ->map(fn (EntityKeyword $keyword) => [
                    'id' => $keyword->id,
                    'keyword' => $keyword->base_keyword,
                    'entity_name' => $keyword->entity_name,
                    'entity_scope' => $keyword->entity_scope,
                    'used' => $keyword->used_at !== null,
                    'used_at' => $keyword->used_at?->toIso8601String(),
                    'created_at' => $keyword->created_at?->toIso8601String(),
                ])
                ->all(),
            'entities' => array_map(
                fn (array $entity) => ['name' => $entity['name'], 'scope' => $entity['scope']],
                $this->entities->entitiesForSite($site),
            ),
            'max' => self::MAX_PER_SITE,
        ];
    }

    /**
     * @param  string[]  $rawKeywords
     * @return array{added:int, duplicates:int, invalid:int}
     */
    public function add(Site $site, array $rawKeywords, ?string $entityName = null, ?string $entityScope = null): array
    {
        $entities = $this->entities->entitiesForSite($site);

        if ($entities === []) {
            throw ValidationException::withMessages(['keywords' => 'The site analysis is not finished yet; try again a little later.']);
        }

        $chosen = null;
        if ($entityName !== null && trim($entityName) !== '') {
            $chosen = collect($entities)->first(fn (array $e) => $e['name'] === trim($entityName) && ($entityScope === null || $e['scope'] === $entityScope));

            if ($chosen === null) {
                throw ValidationException::withMessages(['entity_name' => 'The selected category is not in the site\'s category list.']);
            }
        }

        $stats = ['added' => 0, 'duplicates' => 0, 'invalid' => 0];
        $seen = [];

        DB::transaction(function () use ($site, $rawKeywords, $entities, $chosen, &$stats, $seen) {
            $existingManual = EntityKeyword::where('site_id', $site->id)->where('is_manual', true)->lockForUpdate()->count();
            $relevance = (int) EntityKeyword::where('site_id', $site->id)->max('total_relevance') + 1;
            $existing = EntityKeyword::where('site_id', $site->id)
                ->get(['id', 'base_keyword', 'is_manual'])
                ->keyBy(fn (EntityKeyword $k) => mb_strtolower(self::normalizeLetters(trim($k->base_keyword))));

            foreach ($rawKeywords as $raw) {
                $keyword = self::clean((string) $raw);

                if ($keyword === '' || mb_strlen($keyword) > self::MAX_LENGTH) {
                    $stats['invalid']++;
                    continue;
                }

                $key = mb_strtolower(self::normalizeLetters($keyword));
                if (isset($seen[$key])) {
                    $stats['duplicates']++;
                    continue;
                }
                $seen[$key] = true;

                $row = $existing->get($key);

                if ($row?->is_manual) {
                    $stats['duplicates']++;
                    continue;
                }

                if ($existingManual >= self::MAX_PER_SITE) {
                    throw ValidationException::withMessages(['keywords' => 'At most '.self::MAX_PER_SITE.' manual keywords are allowed per site; delete some old ones.']);
                }

                $entity = $chosen ?? self::guessEntity($entities, $keyword);
                $values = [
                    'entity_scope' => $entity['scope'],
                    'entity_name' => $entity['name'],
                    'total_relevance' => $relevance,
                    'is_manual' => true,
                    'used_at' => null,
                ];

                // همین عبارت قبلاً از تحقیق خودکار آمده بود: همان ردیف دستی می‌شود تا تکراری نشود
                $row
                    ? EntityKeyword::whereKey($row->id)->update($values)
                    : EntityKeyword::create($values + ['site_id' => $site->id, 'base_keyword' => $keyword, 'source_variants' => [$keyword]]);

                $existingManual++;
                $stats['added']++;
            }
        });

        return $stats;
    }

    public function delete(Site $site, int $id): bool
    {
        return EntityKeyword::where('site_id', $site->id)->where('is_manual', true)->whereKey($id)->delete() > 0;
    }

    /** دسته‌ای که بیشترین کلمه‌ی مشترک را با عبارت دارد؛ اگر هیچ‌کدام، Primary (اولین Entity). */
    public static function guessEntity(array $entities, string $keyword): array
    {
        $tokens = self::tokens($keyword);
        $best = $entities[0];
        $bestScore = 0;

        foreach ($entities as $entity) {
            $score = count(array_intersect(self::tokens($entity['name']), $tokens));
            if ($score > $bestScore) {
                [$best, $bestScore] = [$entity, $score];
            }
        }

        return $best;
    }

    public static function clean(string $value): string
    {
        $value = str_replace(['<', '>'], '', strip_tags($value));

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private static function normalizeLetters(string $value): string
    {
        return str_replace(['ي', 'ك', 'ى'], ['ی', 'ک', 'ی'], $value);
    }

    private static function tokens(string $text): array
    {
        $text = mb_strtolower(self::normalizeLetters(str_replace("\u{200C}", ' ', $text)));
        $stop = ['از', 'به', 'در', 'برای', 'با', 'و', 'یا', 'که', 'را', 'یک', 'خرید', 'قیمت'];

        return array_values(array_diff(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], $stop));
    }
}
