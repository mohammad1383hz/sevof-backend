<?php

namespace App\Services\Shopify;

use App\Models\Article;
use App\Models\Banner;
use App\Services\Image\ImageOptimizer;
use App\Support\ContentLanguage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use League\CommonMark\CommonMarkConverter;

/**
 * Article → Shopify ArticleCreateInput/ArticleUpdateInput.
 * Images (cover + gallery) are uploaded to Shopify Files so the store never hotlinks our server.
 */
class ShopifyArticleBuilder
{
    private const IMAGE_DISK = 'public';

    private CommonMarkConverter $markdown;

    public function __construct()
    {
        $this->markdown = new CommonMarkConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    public function build(Article $article, ShopifyClient $client, bool $published, bool $forCreate): array
    {
        $input = [
            'title' => $article->title,
            'body' => $this->buildBody($article, $client),
            'handle' => $article->slug ?: null,
            'summary' => $article->meta_description ? '<p>'.e($article->meta_description).'</p>' : null,
            'isPublished' => $published,
        ];

        // Only on create: the merchant may change these in Shopify, and an update must not undo that.
        if ($forCreate) {
            $input['blogId'] = $this->blogId($client);
            $input['tags'] = self::tagNames($article);
            $input['author'] = ['name' => self::authorName($client)];
        }

        if ($image = $this->cover($article, $client)) {
            $input['image'] = $image;
        }

        // Shopify uses the title as <title> unless global.title_tag is set.
        if ($article->meta_title && $article->meta_title !== $article->title) {
            $input['metafields'] = [[
                'namespace' => 'global',
                'key' => 'title_tag',
                'type' => 'single_line_text_field',
                'value' => $article->meta_title,
            ]];
        }

        return array_filter($input, fn ($v) => $v !== null && $v !== '') + ['isPublished' => $published];
    }

    public static function authorName(ShopifyClient $client): string
    {
        return $client->connection()->author_name ?: $client->connection()->defaultAuthor();
    }

    public function blogId(ShopifyClient $client): string
    {
        $connection = $client->connection();

        if (! $connection->blog_id) {
            $connection->update(['blog_id' => $client->defaultBlogId()]);
        }

        return (string) $connection->blog_id;
    }

    // ---------- Body ----------

    private function buildBody(Article $article, ShopifyClient $client): string
    {
        $sections = $article->sections;
        $gallery = $this->placeGallery($sections, $article->image_gallery, $client);

        $html = $this->bannerHtml($article) ?? '';
        $html .= implode('', $gallery['lead']);

        foreach ($sections as $section) {
            $html .= '<h2>'.$this->inline($section->heading).'</h2>';
            $html .= $this->block($section->content);
            $html .= implode('', $gallery['sections'][$section->position] ?? []);
        }

        return ContentLanguage::isRtl(ContentLanguage::forSite($article->site))
            ? '<div dir="rtl" style="direction:rtl;text-align:right">'.$html.'</div>'
            : $html;
    }

    /** Gallery images grouped by after_section (same placement as the WordPress publisher). */
    private function placeGallery(Collection $sections, mixed $gallery, ShopifyClient $client): array
    {
        $gallery = $this->normalizeGallery($gallery);
        $positions = $sections->pluck('position')->values()->all();

        usort($gallery, fn ($a, $b) => [($a['after_section'] ?? 0), ($a['order'] ?? 0)] <=> [($b['after_section'] ?? 0), ($b['order'] ?? 0)]);

        $lead = [];
        $bySection = [];

        foreach ($gallery as $item) {
            if ((isset($item['status']) && $item['status'] !== 'generated') || ! empty($item['error'])) {
                continue;
            }

            $alt = (string) ($item['alt'] ?? '');
            $url = self::imageUrl($item['path'] ?? null, $client, $alt);

            if ($url === null) {
                continue;
            }

            $figure = '<figure style="text-align:center"><img src="'.e($url).'" alt="'.e($alt).'" style="max-width:100%;height:auto"></figure>';

            $after = $item['after_section'] ?? 0;
            $target = null;

            foreach ($positions as $position) {
                if ($position > $after) {
                    break;
                }
                $target = $position;
            }

            if ($target === null) {
                $lead[] = $figure;
            } else {
                $bySection[$target][] = $figure;
            }
        }

        return ['lead' => $lead, 'sections' => $bySection];
    }

    private function normalizeGallery(mixed $gallery): array
    {
        if ($gallery instanceof Collection) {
            return $gallery->all();
        }

        if (is_string($gallery)) {
            $gallery = json_decode($gallery, true);
        }

        return is_array($gallery) ? $gallery : [];
    }

    private function bannerHtml(Article $article): ?string
    {
        $banner = $article->latestBanner();

        return ($banner && $banner->status === Banner::STATUS_GENERATED && $banner->html) ? $banner->html : null;
    }

    private function cover(Article $article, ShopifyClient $client): ?array
    {
        if ($article->image_status !== 'generated') {
            return null;
        }

        $alt = (string) ($article->image_alt ?? $article->title);
        $url = self::imageUrl($article->image_path, $client, $alt);

        return $url === null ? null : ['url' => $url, 'altText' => $alt];
    }

    /**
     * Address of a stored image the store can use. Uploaded to Shopify Files, or our public address when the
     * merchant's app only has blog access (Shopify then copies the cover itself; images in the text load from Sevof).
     */
    public static function imageUrl(?string $path, ShopifyClient $client, string $alt): ?string
    {
        if (! $client->connection()->can('write_files')) {
            $path = self::storedPath($path);

            return $path === null ? null : Storage::disk(self::IMAGE_DISK)->url($path);
        }

        $file = self::readStoredFile($path);

        return $file === null ? null : $client->uploadImage($file['contents'], $file['filename'], $alt);
    }

    /** Path on the public disk of an absolute or relative path; null if the file is missing. */
    private static function storedPath(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $disk = Storage::disk(self::IMAGE_DISK);
        $root = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $disk->path(''));
        $normalized = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path);

        if (str_starts_with($normalized, $root)) {
            $path = str_replace('\\', '/', ltrim(substr($normalized, strlen($root)), '\\/'));
        }

        return $disk->exists($path) ? $path : null;
    }

    /**
     * Reads an image from the public disk (absolute or relative path), re-encoding large/non-WebP files.
     *
     * @return array{contents: string, filename: string}|null
     */
    public static function readStoredFile(?string $path): ?array
    {
        $path = self::storedPath($path);

        if ($path === null) {
            return null;
        }

        $disk = Storage::disk(self::IMAGE_DISK);
        $contents = $disk->get($path);
        $filename = basename($path);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if ($ext !== 'webp' || strlen($contents) > ImageOptimizer::TARGET_BYTES) {
            [$contents, $newExt] = app(ImageOptimizer::class)->optimize($contents, $ext ?: 'jpg');
            $filename = pathinfo($filename, PATHINFO_FILENAME).'.'.$newExt;
        }

        return ['contents' => $contents, 'filename' => $filename];
    }

    // ---------- Text helpers ----------

    private function block(?string $text): string
    {
        return $text ? trim((string) $this->markdown->convert($text)->getContent()) : '';
    }

    private function inline(?string $text): string
    {
        if (! $text) {
            return '';
        }

        $html = trim((string) $this->markdown->convert($text)->getContent());

        return trim(preg_replace('/^<p>(.*)<\/p>$/s', '$1', $html) ?? $html);
    }

    public static function tagNames(Article $article): array
    {
        $siteTags = collect($article->site->tags ?? []);

        $existing = collect($article->wp_tag_ids ?? [])
            ->map(fn ($id) => $siteTags->firstWhere('id', $id)['name'] ?? null)
            ->filter();

        $new = collect($article->wp_new_tags ?? [])
            ->map(fn ($name) => trim((string) $name))
            ->filter();

        return $existing->merge($new)->unique()->values()->all();
    }
}
