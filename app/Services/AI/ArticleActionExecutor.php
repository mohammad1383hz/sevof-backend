<?php

namespace App\Services\AI;

use App\Http\Controllers\Api\ArticleController;
use App\Models\Article;
use App\Models\ArticleSection;
use App\Services\SubscriptionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ArticleActionExecutor
{
    public function __construct(
        private readonly ArticleWriterService $writer,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $actions
     * @param  string  $model  مدلی که کاربر برای این پیامِ چت انتخاب کرده.
     * @return array<int, array<string, mixed>>
     */
    public function execute(Article $article, array $actions, string $model): array
    {
        $results = [];

        foreach ($actions as $action) {
            $type = $action['type'] ?? null;

            try {
                $results[] = match ($type) {
                    'UPDATE_SECTION' => $this->handleUpdateSection($article, $action, $model),
                    'ADD_SECTION' => $this->handleAddSection($article, $action, $model),
                    'DELETE_SECTION' => $this->handleDeleteSection($article, $action),
                    'MOVE_SECTION' => $this->handleMoveSection($article, $action),
                    'CHANGE_TITLE' => $this->handleChangeTitle($article, $action),
                    'CHANGE_META' => $this->handleChangeMeta($article, $action),
                    'REWRITE_ARTICLE' => $this->handleRewriteArticle(
                        $article,
                        'این بخش را با حفظ معنا بازنویسی کن.',
                        $model,
                    ),
                    'CHANGE_TONE' => ! empty($action['section_id'])
                        ? $this->handleUpdateSection($article, [
                            'section_id' => $action['section_id'],
                            'instruction' => 'لحن این بخش را به این‌صورت تغییر بده: '.($action['tone'] ?? ''),
                        ], $model)
                        : $this->handleRewriteArticle(
                            $article,
                            'لحن این بخش را به این‌صورت تغییر بده: '.($action['tone'] ?? ''),
                            $model,
                        ),
                    'SHORTEN_OR_EXPAND_ARTICLE' => $this->handleShortenOrExpand($article, $action, $model),
                    'EDIT_FEATURED_IMAGE' => $this->handleImage($article, 'regenerateImage', ['prompt' => $action['instruction'] ?? '']),
                    'EDIT_GALLERY_IMAGE' => $this->handleImage($article, 'regenerateGalleryImage', [
                        'index' => (int) ($action['gallery_index'] ?? -1),
                        'prompt' => $action['instruction'] ?? '',
                    ]),
                    'ADD_IMAGE' => $this->handleAddImage($article, $action),
                    default => ['type' => $type, 'ok' => false, 'error' => 'Unknown action type.'],
                };
            } catch (\Throwable $e) {
                Log::error('ai.article_executor.action_failed', [
                    'article_id' => $article->id,
                    'action' => $action,
                    'error' => $e->getMessage(),
                ]);

                $results[] = ['type' => $type, 'ok' => false, 'error' => $e->getMessage()];
            }
        }

        return $results;
    }

    /**
     * ساخت/ویرایش تصویر از چت، از همان مسیر دکمه‌ی «ویرایش تصویر» (همان بررسی اشتراک و کریدیت،
     * قفل تولید هم‌زمان، بازنویسی پرامپت و نام فایل سئو).
     * shortcut: متد کنترلر با Request ساختگی صدا زده می‌شود؛ اگر مسیر سومی لازم شد، منطقش به یک سرویس برود.
     */
    private function handleImage(Article $article, string $method, array $input): array
    {
        $type = $method === 'regenerateImage' ? 'EDIT_FEATURED_IMAGE' : 'EDIT_GALLERY_IMAGE';
        $user = $article->site->user;

        if (! app(SubscriptionService::class)->hasAvailableCredit($user)) {
            return ['type' => $type, 'ok' => false, 'error' => 'Generating an image needs an active plan with enough credits.'];
        }

        $request = Request::create('/', 'POST', $input);
        $request->setUserResolver(fn () => $user);

        try {
            $response = app()->call([app(ArticleController::class), $method], [
                'request' => $request,
                'site' => $article->site,
                'article' => $article,
            ]);
        } catch (ValidationException $e) {
            return ['type' => $type, 'ok' => false, 'error' => collect($e->errors())->flatten()->first()];
        }

        $ok = $response->getStatusCode() < 300;

        return ['type' => $type, 'ok' => $ok] + ($ok ? [] : ['error' => $response->getData(true)['message'] ?? 'Image generation failed.']);
    }

    /** تصویر تازه بعد از یک بخش: آیتم گالری اضافه می‌شود و از همان مسیر تولید تصویر گالری ساخته می‌شود. */
    private function handleAddImage(Article $article, array $action): array
    {
        $section = ArticleSection::where('article_id', $article->id)->find($action['section_id'] ?? null)
            ?? $article->sections()->orderBy('position')->first();

        if (! $section) {
            return ['type' => 'ADD_IMAGE', 'ok' => false, 'error' => 'No section was found to place the image in.'];
        }

        $gallery = is_array($article->image_gallery) ? array_values($article->image_gallery) : [];
        $gallery[] = [
            'order' => count($gallery) + 1,
            'prompt' => (string) ($action['instruction'] ?? ''),
            'alt' => $section->heading,
            'file_name' => null,
            'after_section' => $section->position,
            'path' => null,
            'url' => null,
            'status' => 'pending',
            'error' => null,
        ];
        $article->update(['image_gallery' => $gallery, 'image_count' => max((int) $article->image_count, count($gallery) + 1)]);

        $result = $this->handleImage($article, 'regenerateGalleryImage', [
            'index' => count($gallery) - 1,
            'prompt' => (string) ($action['instruction'] ?? '') ?: $section->heading,
        ]);

        if (! $result['ok']) {
            // آیتم نیمه‌کاره نماند تا در انتشار یا شمارش تصاویر خطا نسازد
            $fresh = $article->fresh();
            $article->update(['image_gallery' => array_slice(array_values((array) $fresh->image_gallery), 0, -1)]);
        }

        return ['type' => 'ADD_IMAGE'] + $result;
    }

    private function handleUpdateSection(Article $article, array $action, string $model): array
    {
        $section = ArticleSection::where('article_id', $article->id)->findOrFail($action['section_id']);

        $result = $this->writer->chatEdit(
            article: $article,
            targetType: 'section',
            targetLabel: $section->heading,
            currentValue: $section->content,
            history: [],
            userMessage: (string) $action['instruction'],
            model: $model,
        );

        if (! empty($result['updated_content'])) {
            $section->update(['content' => $result['updated_content']]);
        }

        return [
            'type' => 'UPDATE_SECTION',
            'ok' => true,
            'section_id' => $section->id,
            'reply' => $result['reply'],
        ];
    }

    private function handleAddSection(Article $article, array $action, string $model): array
    {
        $insertPosition = $this->resolveAddSectionPosition($article, $action);

        DB::transaction(function () use ($article, $insertPosition) {
            ArticleSection::where('article_id', $article->id)
                ->where('position', '>=', $insertPosition)
                ->increment('position');
        });

        $section = ArticleSection::create([
            'article_id' => $article->id,
            'type' => 'section',
            'heading' => $action['section_title'] ?? $action['new_title'] ?? 'بخش جدید',
            'subheadings' => [],
            'key_points' => ! empty($action['instruction']) ? [$action['instruction']] : [],
            'target_words' => 400,
            'position' => $insertPosition,
            'content' => null,
        ]);

        $content = $this->writer->generateSection($section, $model);

        $section->update([
            'content' => $content,
            'status' => ArticleSection::STATUS_GENERATED,
        ]);

        return ['type' => 'ADD_SECTION', 'ok' => true, 'section_id' => $section->id];
    }

    private function resolveAddSectionPosition(Article $article, array $action): int
    {
        $sections = $article->sections()->orderBy('position')->get(['id', 'position', 'type']);

        $boundary = $sections->first(fn ($s) => in_array($s->type, ['faq', 'conclusion'], true));
        $boundaryPosition = $boundary?->position ?? (($sections->max('position') ?? -1) + 1);

        $targetPosition = $boundaryPosition;

        if (! empty($action['after_section_id'])) {
            $afterSection = $sections->firstWhere('id', $action['after_section_id']);
            if ($afterSection) {
                $targetPosition = min($afterSection->position + 1, $boundaryPosition);
            }
        }

        return $targetPosition;
    }

    private function handleDeleteSection(Article $article, array $action): array
    {
        $section = ArticleSection::where('article_id', $article->id)->findOrFail($action['section_id']);
        $sectionId = $section->id;
        $section->delete();

        return ['type' => 'DELETE_SECTION', 'ok' => true, 'section_id' => $sectionId];
    }

    private function handleMoveSection(Article $article, array $action): array
    {
        $section = ArticleSection::where('article_id', $article->id)->findOrFail($action['section_id']);
        $section->update(['position' => $action['new_position']]);

        return ['type' => 'MOVE_SECTION', 'ok' => true, 'section_id' => $section->id];
    }

    private function handleChangeTitle(Article $article, array $action): array
    {
        $article->update(['title' => $action['new_title']]);

        return ['type' => 'CHANGE_TITLE', 'ok' => true];
    }

    private function handleChangeMeta(Article $article, array $action): array
    {
        $payload = array_filter([
            'meta_title' => $action['meta_title'] ?? null,
            'meta_description' => $action['meta_description'] ?? null,
        ]);

        $article->update($payload);

        return ['type' => 'CHANGE_META', 'ok' => true];
    }

    private function handleRewriteArticle(Article $article, string $instruction, string $model): array
    {
        $sections = $article->sections()->orderBy('position')->get();
        $updated = [];

        foreach ($sections as $section) {
            $result = $this->writer->chatEdit(
                article: $article,
                targetType: 'section',
                targetLabel: $section->heading,
                currentValue: $section->content,
                history: [],
                userMessage: $instruction,
                model: $model,
            );

            if (! empty($result['updated_content'])) {
                $section->update(['content' => $result['updated_content']]);
                $updated[] = $section->id;
            }
        }

        return ['type' => 'REWRITE_ARTICLE', 'ok' => true, 'updated_section_ids' => $updated];
    }

    /**
     * اگر Planner یک section_id مشخص کرده باشد، فقط همان section اجرا می‌شود
     * (نه کل مقاله) — این جلوی مصرف اضافیِ توکن/زمان وقتی کاربر فقط یک بخش
     * را خواسته را می‌گیرد.
     */
    private function handleShortenOrExpand(Article $article, array $action, string $model): array
    {
        $direction = ($action['direction'] ?? '') === 'shorten' ? 'کوتاه‌تر' : 'مفصل‌تر';
        $instruction = "این بخش را {$direction} کن. ".($action['instruction'] ?? '');

        if (! empty($action['section_id'])) {
            return $this->handleUpdateSection($article, [
                'section_id' => $action['section_id'],
                'instruction' => $instruction,
            ], $model);
        }

        return $this->handleRewriteArticle($article, $instruction, $model);
    }
}
