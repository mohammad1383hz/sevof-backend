<?php

namespace App\Services\SeoAudit;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * تحلیل قطعی (بدون هوش مصنوعی) یک صفحه‌ی HTML: استخراج داده‌های سئو و ایرادهای سطح صفحه.
 * ایرادهایی که به بقیه‌ی صفحه‌ها نیاز دارند (تکراری، یتیم، canonical خراب و…) در SeoAuditService پیدا می‌شوند.
 */
final class PageAnalyzer
{
    public const TITLE_MIN = 30;

    public const TITLE_MAX = 60;

    public const DESC_MIN = 70;

    public const DESC_MAX = 160;

    public const THIN_WORDS = 300;

    public const SLOW_MS = 1500;

    public const LARGE_HTML_BYTES = 1048576;

    public const URL_MAX = 115;

    private const ARTICLE_TYPES = ['Article', 'BlogPosting', 'NewsArticle'];

    private const SKIP_EXTENSIONS = '/\.(jpe?g|png|gif|webp|avif|svg|ico|bmp|pdf|zip|rar|7z|gz|mp3|mp4|webm|avi|mov|css|js|json|xml|txt|docx?|xlsx?|pptx?|woff2?|ttf|eot|apk|exe)$/i';

    /**
     * @param  array<string,string>  $headers  نام هدر با حروف کوچک
     * @return array داده‌ی صفحه (در ستون data ذخیره می‌شود)
     */
    public function analyze(string $url, string $html, array $headers = []): array
    {
        $document = new DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
        libxml_clear_errors();
        $xpath = new DOMXPath($document);

        $base = $this->baseHref($xpath, $url);

        $titles = [];
        foreach ($xpath->query('//title[not(ancestor::svg)]') as $node) {
            $titles[] = self::clean($node->textContent);
        }

        $descriptions = [];
        foreach ($xpath->query('//meta[translate(@name,"DESCRIPTON","descripton")="description"]') as $node) {
            $descriptions[] = self::clean($node->getAttribute('content'));
        }

        $robots = [];
        foreach ($xpath->query('//meta[translate(@name,"ROBTSGOGLE","robtsgogle")="robots" or translate(@name,"ROBTSGOGLE","robtsgogle")="googlebot"]') as $node) {
            $robots[] = strtolower($node->getAttribute('content'));
        }

        $canonicals = [];
        foreach ($xpath->query('//link[translate(@rel,"CANONIL","canonil")="canonical"]') as $node) {
            $href = trim($node->getAttribute('href'));
            if ($href !== '') {
                $canonicals[] = self::absolute($href, $base);
            }
        }

        $headings = [];
        foreach ($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6') as $node) {
            $headings[] = ['level' => (int) substr($node->nodeName, 1), 'text' => mb_substr(self::clean($node->textContent), 0, 300)];
        }

        $og = [];
        foreach ($xpath->query('//meta[starts-with(@property,"og:")]') as $node) {
            $og[$node->getAttribute('property')] = trim($node->getAttribute('content'));
        }

        $htmlNode = $xpath->query('//html')->item(0);
        $bodyNode = $xpath->query('//body')->item(0);
        $bodyClass = $bodyNode instanceof DOMElement ? ' '.$bodyNode->getAttribute('class').' ' : '';
        $text = $this->mainText($xpath);
        $words = $text === '' ? 0 : count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY));

        [$internal, $external] = $this->links($xpath, $base, $url);
        $schema = $this->schema($xpath);

        return [
            'title_tags' => $titles,
            'title' => $titles[0] ?? null,
            'meta_descriptions' => $descriptions,
            'meta_description' => $descriptions[0] ?? null,
            'robots' => implode(',', $robots),
            'x_robots' => strtolower($headers['x-robots-tag'] ?? ''),
            'canonicals' => array_values(array_unique($canonicals)),
            'lang' => $htmlNode instanceof DOMElement ? trim($htmlNode->getAttribute('lang')) : '',
            'viewport' => $xpath->query('//meta[translate(@name,"VIEWPORT","viewport")="viewport"]')->length > 0,
            'headings' => $headings,
            'h1' => array_values(array_column(array_filter($headings, fn ($h) => $h['level'] === 1), 'text')),
            'word_count' => $words,
            'text_hash' => $words >= 50 ? sha1(mb_strtolower($text)) : null,
            // خلاصه‌ی متن برای نوشتن عنوان/توضیح با هوش مصنوعی وقتی متن خام صفحه در دسترس نیست (برگه، محصول، صفحه‌ی اصلی)
            'excerpt' => mb_substr($text, 0, 1500),
            'icon' => $xpath->query('//link[contains(translate(@rel,"ICON","icon"),"icon")]')->length > 0,
            'og' => array_intersect_key($og, array_flip(['og:title', 'og:description', 'og:image', 'og:type'])),
            'is_product' => str_contains($bodyClass, ' single-product ') || ($og['og:type'] ?? '') === 'product',
            'is_article' => str_contains($bodyClass, ' single-post ') || ($og['og:type'] ?? '') === 'article',
            'persian' => str_starts_with(strtolower($htmlNode instanceof DOMElement ? $htmlNode->getAttribute('lang') : ''), 'fa')
                || preg_match('/[پچژگ]/u', $text.' '.implode(' ', $titles)) === 1,
            'internal_links' => $internal,
            'external_links' => $external,
            'images' => $this->images($xpath, $base),
            'mixed_content' => str_starts_with($url, 'https://') ? $this->mixedContent($xpath, $base) : [],
            'schema' => $schema,
        ];
    }

    /**
     * ایرادهای سطح صفحه از روی داده‌ی analyze.
     *
     * @return array<string, array> کد ایراد => جزئیات
     */
    public function issues(string $url, array $data, int $sizeBytes, int $loadMs, bool $isHome): array
    {
        $issues = [];
        $title = (string) ($data['title'] ?? '');
        $titleLength = mb_strlen($title);
        $description = (string) ($data['meta_description'] ?? '');
        $descriptionLength = mb_strlen($description);
        $noindex = self::isNoindex($data);

        if ($title === '') {
            $issues['title_missing'] = [];
        } elseif ($titleLength < self::TITLE_MIN) {
            $issues['title_short'] = ['value' => $title, 'length' => $titleLength];
        } elseif ($titleLength > self::TITLE_MAX) {
            $issues['title_long'] = ['value' => $title, 'length' => $titleLength];
        }

        if (count(array_unique(array_filter($data['title_tags']))) > 1) {
            $issues['title_multiple'] = ['values' => $data['title_tags']];
        }

        if ($description === '') {
            $issues['meta_desc_missing'] = [];
        } elseif ($descriptionLength < self::DESC_MIN) {
            $issues['meta_desc_short'] = ['value' => $description, 'length' => $descriptionLength];
        } elseif ($descriptionLength > self::DESC_MAX) {
            $issues['meta_desc_long'] = ['value' => $description, 'length' => $descriptionLength];
        }

        $h1Count = count($data['h1']);
        if ($h1Count === 0) {
            $issues['h1_missing'] = [];
        } elseif ($h1Count > 1) {
            $issues['h1_multiple'] = ['values' => $data['h1']];
        }

        $empty = array_values(array_filter($data['headings'], fn ($h) => $h['text'] === ''));
        if ($empty !== []) {
            $issues['heading_empty'] = ['levels' => array_map(fn ($h) => 'H'.$h['level'], $empty)];
        }

        $skips = [];
        $previous = null;
        foreach ($data['headings'] as $heading) {
            if ($previous !== null && $heading['level'] > $previous + 1) {
                $skips[] = 'H'.$previous.' ← H'.$heading['level'].($heading['text'] !== '' ? ': '.mb_substr($heading['text'], 0, 80) : '');
            }
            $previous = $heading['level'];
        }
        if ($skips !== []) {
            $issues['heading_skip'] = ['skips' => array_slice($skips, 0, 10)];
        }

        if (! $noindex && ! $isHome && $data['word_count'] < self::THIN_WORDS) {
            $issues['thin_content'] = ['words' => $data['word_count']];
        }

        if ($data['persian']) {
            $arabicIn = [];
            foreach (['title' => [$title], 'meta_description' => [$description], 'headings' => array_column($data['headings'], 'text')] as $field => $values) {
                foreach ($values as $value) {
                    if (preg_match('/[يك]/u', (string) $value)) {
                        $arabicIn[] = $field;
                        break;
                    }
                }
            }
            if ($arabicIn !== []) {
                $issues['arabic_chars'] = ['fields' => $arabicIn];
            }
        }

        if (empty($data['og']['og:title']) || empty($data['og']['og:image'])) {
            $issues['og_missing'] = ['missing' => array_values(array_filter(['og:title', 'og:image'], fn ($k) => empty($data['og'][$k])))];
        }

        if ($noindex) {
            $issues['noindex'] = ['robots' => trim($data['robots'].' '.$data['x_robots'])];
        }

        if ($data['canonicals'] === []) {
            $issues['canonical_missing'] = [];
        } elseif (count($data['canonicals']) > 1) {
            $issues['canonical_multiple'] = ['values' => $data['canonicals']];
        } elseif (self::comparable($data['canonicals'][0]) !== self::comparable($url)) {
            $issues['canonical_other'] = ['canonical' => $data['canonicals'][0]];
        }

        if (! $data['viewport']) {
            $issues['viewport_missing'] = [];
        }

        if ($data['lang'] === '') {
            $issues['lang_missing'] = [];
        }

        if ($data['mixed_content'] !== []) {
            $issues['mixed_content'] = ['resources' => array_slice($data['mixed_content'], 0, 20), 'count' => count($data['mixed_content'])];
        }

        if ($sizeBytes > self::LARGE_HTML_BYTES) {
            $issues['large_html'] = ['bytes' => $sizeBytes];
        }

        if ($loadMs > self::SLOW_MS) {
            $issues['slow_page'] = ['ms' => $loadMs];
        }

        $urlProblems = self::urlProblems($url);
        if ($urlProblems !== []) {
            $issues['url_bad_format'] = ['problems' => $urlProblems];
        }

        $selfKey = self::comparable($url);
        if (array_filter($data['internal_links'], fn ($l) => self::comparable($l) !== $selfKey) === []) {
            $issues['no_internal_outlinks'] = [];
        }

        $noAlt = [];
        $noSize = [];
        foreach ($data['images'] as $image) {
            if ($image['tiny']) {
                continue;
            }
            if ($image['alt'] === null || trim($image['alt']) === '') {
                $noAlt[] = $image['src'];
            }
            if (! $image['svg'] && ! ($image['sized'] ?? false) && ($image['width'] === null || $image['height'] === null)) {
                $noSize[] = $image['src'];
            }
        }
        if ($noAlt !== []) {
            $issues['img_alt_missing'] = ['images' => array_slice(array_values(array_unique($noAlt)), 0, 50), 'count' => count(array_unique($noAlt))];
        }
        if ($noSize !== []) {
            $issues['img_no_dimensions'] = ['images' => array_slice(array_values(array_unique($noSize)), 0, 50), 'count' => count(array_unique($noSize))];
        }

        $schema = $data['schema'];
        if ($schema['invalid'] !== []) {
            $issues['schema_invalid'] = ['errors' => $schema['invalid']];
        }
        foreach (['product' => 'schema_product_incomplete', 'article' => 'schema_article_incomplete', 'breadcrumb' => 'schema_breadcrumb_incomplete'] as $key => $code) {
            if ($schema['missing'][$key] !== []) {
                $issues[$code] = ['missing' => $schema['missing'][$key]];
            }
        }
        if ($schema['duplicates'] !== []) {
            $issues['schema_duplicate'] = ['types' => $schema['duplicates']];
        }
        if ($data['is_product'] && ! in_array('Product', $schema['types'], true)) {
            $issues['schema_product_missing'] = [];
        }

        return $issues;
    }

    public static function isNoindex(array $data): bool
    {
        return str_contains((string) ($data['robots'] ?? ''), 'noindex') || str_contains((string) ($data['x_robots'] ?? ''), 'noindex');
    }

    /** آدرس مطلق، بدون # و پارامترهای ردیابی؛ میزبان با حروف کوچک (www حفظ می‌شود چون خودش ایراد است). */
    public static function absolute(string $href, string $base): string
    {
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $href = preg_replace('/#.*$/', '', $href);
        $baseParts = parse_url($base);
        $scheme = $baseParts['scheme'] ?? 'https';
        $origin = $scheme.'://'.($baseParts['host'] ?? '').(isset($baseParts['port']) ? ':'.$baseParts['port'] : '');

        if (str_starts_with($href, '//')) {
            $href = $scheme.':'.$href;
        } elseif (str_starts_with($href, '/')) {
            $href = $origin.$href;
        } elseif (str_starts_with($href, '?')) {
            $href = $origin.($baseParts['path'] ?? '/').$href;
        } elseif (! preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            $dir = preg_replace('#/[^/]*$#', '/', $baseParts['path'] ?? '/');
            $href = $origin.($href === '' ? ($baseParts['path'] ?? '/') : $dir.$href);
        }

        $parts = parse_url($href);
        if (! is_array($parts) || empty($parts['host'])) {
            return $href;
        }

        $path = $parts['path'] ?? '/';
        // ‎/a/./b و /a/../b
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        $path = implode('/', $segments) ?: '/';
        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        $query = '';
        if (! empty($parts['query'])) {
            parse_str($parts['query'], $params);
            foreach (array_keys($params) as $key) {
                if (preg_match('/^(utm_|fbclid|gclid|yclid|_ga)/i', (string) $key)) {
                    unset($params[$key]);
                }
            }
            $query = $params === [] ? '' : '?'.http_build_query($params);
        }

        return strtolower($parts['scheme'] ?? $scheme).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '').$path.$query;
    }

    /** کلید مقایسه: بدون اسلش پایانی و www و با مسیر decode شده. */
    public static function comparable(string $url): string
    {
        $parts = parse_url($url);
        $host = preg_replace('/^www\./', '', strtolower($parts['host'] ?? ''));
        $path = rtrim(rawurldecode($parts['path'] ?? ''), '/');

        return $host.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    public static function isInternal(string $url, string $host): bool
    {
        $urlHost = preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));

        return $urlHost !== '' && $urlHost === preg_replace('/^www\./', '', strtolower($host));
    }

    public static function crawlable(string $url): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return preg_match('#^https?://#i', $url) === 1
            && ! preg_match(self::SKIP_EXTENSIONS, $path)
            && ! preg_match('#/(wp-admin|wp-login\.php|wp-json|feed|xmlrpc\.php|cart|checkout|my-account)(/|$)#i', $path)
            && ! preg_match('/(^|&)(add-to-cart|replytocom|share|orderby|filter_|min_price|max_price)=/i', (string) parse_url($url, PHP_URL_QUERY));
    }

    /** @return list<string> */
    /**
     * صفحه‌ی دوم به بعدِ یک فهرست یا نوشته‌ی چندصفحه‌ای (/page/2، /slug/3/، ?paged=3): عنوان و توضیحش از صفحه‌ی اول می‌آید.
     * /slug/3/ نوشتن عنوان روی خودِ برگه است؛ tamiriran.com «تعمیر ماشین ظرفشویی ۳» گرفت. /2024/05/ و /archives/12 فهرست نیستند.
     */
    public static function isPaginated(string $url): bool
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $path = (string) parse_url($url, PHP_URL_PATH);

        return preg_match('#/page/\d+/?$#', $path) === 1
            || (preg_match('#/([^/]*\D[^/]*)/([2-9]|[1-9]\d)/?$#', $path, $m) === 1 && strtolower($m[1]) !== 'archives')
            || (int) ($query['paged'] ?? $query['page'] ?? $query['product-page'] ?? $query['pagenum'] ?? 0) > 1;
    }

    public static function urlProblems(string $url): array
    {
        $parts = parse_url($url);
        $path = $parts['path'] ?? '/';
        $problems = [];

        if (preg_match('/[A-Z]/', $path)) {
            $problems[] = 'حروف بزرگ انگلیسی';
        }
        if (str_contains($path, '_')) {
            $problems[] = 'زیرخط (_) به‌جای خط تیره';
        }
        if (str_contains($path, '//')) {
            $problems[] = 'اسلش تکراری';
        }
        if (mb_strlen(rawurldecode($path)) > self::URL_MAX) {
            $problems[] = 'آدرس بیش از '.self::URL_MAX.' کاراکتر';
        }
        if (! empty($parts['query']) && substr_count($parts['query'], '&') >= 2) {
            $problems[] = 'پارامترهای زیاد';
        }

        return $problems;
    }

    private function baseHref(DOMXPath $xpath, string $url): string
    {
        $base = $xpath->query('//base[@href]')->item(0);

        return $base instanceof DOMElement ? self::absolute($base->getAttribute('href'), $url) : $url;
    }

    /** متن اصلی صفحه بدون منو، هدر، فوتر، اسکریپت و استایل. */
    private function mainText(DOMXPath $xpath): string
    {
        $root = $xpath->query('//main')->item(0) ?? $xpath->query('//article')->item(0) ?? $xpath->query('//body')->item(0);

        if (! $root) {
            return '';
        }

        $clone = $root->cloneNode(true);
        $doc = new DOMDocument;
        $doc->appendChild($doc->importNode($clone, true));
        $cloneXpath = new DOMXPath($doc);

        foreach (iterator_to_array($cloneXpath->query('//script|//style|//noscript|//nav|//header|//footer|//aside|//form|//svg|//template')) as $node) {
            $node->parentNode?->removeChild($node);
        }

        return self::clean($doc->textContent);
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function links(DOMXPath $xpath, string $base, string $url): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $internal = [];
        $external = [];

        foreach ($xpath->query('//a[@href]') as $node) {
            $href = trim($node->getAttribute('href'));

            if ($href === '' || str_starts_with($href, '#') || preg_match('#^(mailto|tel|javascript|sms|whatsapp|tg|data):#i', $href)) {
                continue;
            }

            $absolute = self::absolute($href, $base);

            if (! preg_match('#^https?://#i', $absolute)) {
                continue;
            }

            if (self::isInternal($absolute, $host)) {
                $internal[$absolute] = true;
            } else {
                $external[$absolute] = true;
            }
        }

        return [array_keys($internal), array_slice(array_keys($external), 0, 100)];
    }

    /** @return list<array{src:string, alt:?string, width:?int, height:?int, sized:bool, tiny:bool, svg:bool}> */
    private function images(DOMXPath $xpath, string $base): array
    {
        $images = [];

        foreach ($xpath->query('//img[not(ancestor::noscript)]') as $node) {
            /** @var DOMElement $node */
            $src = '';
            foreach (['data-src', 'data-lazy-src', 'data-original', 'src'] as $attribute) {
                $value = trim($node->getAttribute($attribute));
                if ($value !== '' && ! str_starts_with($value, 'data:')) {
                    $src = $value;
                    break;
                }
            }

            if ($src === '') {
                continue;
            }

            $width = ctype_digit(trim($node->getAttribute('width'))) ? (int) $node->getAttribute('width') : null;
            $height = ctype_digit(trim($node->getAttribute('height'))) ? (int) $node->getAttribute('height') : null;
            $absolute = self::absolute($src, $base);
            $style = $node->getAttribute('style').' '.$node->getAttribute('class');

            $images[] = [
                // جای تصویر بدون width هم رزرو است: aspect-ratio در CSS، یا ارتفاع ثابت (مثل لوگوی قالب میکسین)؛ جابه‌جایی (CLS) ندارد
                'sized' => (bool) preg_match('/aspect-ratio\s*:/i', $style) || ($height !== null && ! preg_match('/\bh-auto\b|height\s*:\s*auto/i', $style)),
                'src' => $absolute,
                'alt' => $node->hasAttribute('alt') ? $node->getAttribute('alt') : null,
                'width' => $width,
                'height' => $height,
                // پیکسل ردیابی (۱×۱) بررسی نمی‌شود
                'tiny' => ($width !== null && $width <= 2) || ($height !== null && $height <= 2),
                'svg' => (bool) preg_match('/\.svg($|\?)/i', $absolute),
            ];

            if (count($images) >= 150) {
                break;
            }
        }

        return $images;
    }

    /** @return list<string> */
    private function mixedContent(DOMXPath $xpath, string $base): array
    {
        $found = [];

        foreach ($xpath->query('//img[@src]|//script[@src]|//iframe[@src]|//source[@src]|//video[@src]|//audio[@src]|//link[@href and contains(translate(@rel,"STYLEHN","stylehn"),"stylesheet")]') as $node) {
            /** @var DOMElement $node */
            $value = trim($node->getAttribute($node->nodeName === 'link' ? 'href' : 'src'));

            if (str_starts_with(strtolower($value), 'http://')) {
                $found[$value] = true;
            }
        }

        return array_keys($found);
    }

    /**
     * @return array{types: list<string>, invalid: list<string>, missing: array{product: list<string>, article: list<string>, breadcrumb: list<string>}, duplicates: list<string>}
     */
    private function schema(DOMXPath $xpath): array
    {
        $items = [];
        $invalid = [];

        foreach ($xpath->query('//script[translate(@type,"APLICTONJSD","aplictonjsd")="application/ld+json"]') as $index => $node) {
            $raw = trim($node->textContent);
            $raw = preg_replace('#^\s*<!--|-->\s*$#', '', $raw);

            if ($raw === '') {
                continue;
            }

            $decoded = json_decode($raw, true);

            if (! is_array($decoded)) {
                $invalid[] = 'بلوک '.($index + 1).': '.(json_last_error_msg() ?: 'JSON نامعتبر').' — '.mb_substr(self::clean($raw), 0, 120);

                continue;
            }

            foreach (self::flattenSchema($decoded) as $item) {
                $items[] = $item;
            }
        }

        $types = [];
        $counts = [];
        $missing = ['product' => [], 'article' => [], 'breadcrumb' => []];

        foreach ($items as $item) {
            $itemTypes = (array) ($item['@type'] ?? []);
            // فقط ارجاع (@id) است، نه تعریف
            $isDefinition = count(array_diff(array_keys($item), ['@id', '@type', '@context'])) > 0;

            foreach ($itemTypes as $type) {
                if (! is_string($type)) {
                    continue;
                }
                $types[] = $type;
                if ($isDefinition) {
                    $counts[$type] = ($counts[$type] ?? 0) + 1;
                }
            }

            if (! $isDefinition) {
                continue;
            }

            if (in_array('Product', $itemTypes, true)) {
                $missing['product'] = array_merge($missing['product'], self::productMissing($item));
            }
            if (array_intersect(self::ARTICLE_TYPES, $itemTypes) !== []) {
                foreach (['headline', 'datePublished', 'author', 'image'] as $field) {
                    if (empty($item[$field])) {
                        $missing['article'][] = $field;
                    }
                }
            }
            if (in_array('BreadcrumbList', $itemTypes, true)) {
                $missing['breadcrumb'] = array_merge($missing['breadcrumb'], self::breadcrumbMissing($item));
            }
        }

        $duplicates = [];
        foreach (['Product', 'BreadcrumbList', 'FAQPage', 'Organization', 'WebSite', ...self::ARTICLE_TYPES] as $type) {
            if (($counts[$type] ?? 0) > 1) {
                $duplicates[] = $type.' × '.$counts[$type];
            }
        }

        return [
            'types' => array_values(array_unique($types)),
            'invalid' => $invalid,
            'missing' => array_map(fn ($list) => array_values(array_unique($list)), $missing),
            'duplicates' => $duplicates,
        ];
    }

    /** @return list<array> */
    private static function flattenSchema(array $node): array
    {
        if ($node === []) {
            return [];
        }

        if (array_is_list($node)) {
            return array_merge([], ...array_map(fn ($child) => is_array($child) ? self::flattenSchema($child) : [], $node));
        }

        $items = isset($node['@type']) ? [$node] : [];

        if (isset($node['@graph']) && is_array($node['@graph'])) {
            $items = array_merge($items, self::flattenSchema($node['@graph']));
        }

        return $items;
    }

    /** @return list<string> */
    private static function productMissing(array $item): array
    {
        $missing = [];

        if (empty($item['name'])) {
            $missing[] = 'name';
        }
        if (empty($item['image'])) {
            $missing[] = 'image';
        }
        if (empty($item['offers']) && empty($item['review']) && empty($item['aggregateRating'])) {
            $missing[] = 'offers';

            return $missing;
        }

        if (! empty($item['offers']) && is_array($item['offers'])) {
            $offers = array_is_list($item['offers']) ? $item['offers'] : [$item['offers']];

            foreach ($offers as $offer) {
                if (! is_array($offer)) {
                    continue;
                }
                if (! isset($offer['price']) && ! isset($offer['lowPrice']) && empty($offer['priceSpecification'])) {
                    $missing[] = 'offers.price';
                }
                if (empty($offer['priceCurrency']) && empty($offer['priceSpecification'])) {
                    $missing[] = 'offers.priceCurrency';
                }
                if (empty($offer['availability']) && ! in_array('AggregateOffer', (array) ($offer['@type'] ?? []), true)) {
                    $missing[] = 'offers.availability';
                }
            }
        }

        return $missing;
    }

    /** @return list<string> */
    private static function breadcrumbMissing(array $item): array
    {
        $elements = $item['itemListElement'] ?? null;

        if (! is_array($elements) || $elements === []) {
            return ['itemListElement'];
        }

        $missing = [];
        $elements = array_is_list($elements) ? $elements : [$elements];
        $last = count($elements) - 1;

        foreach ($elements as $index => $element) {
            if (! is_array($element)) {
                continue;
            }
            if (! isset($element['position'])) {
                $missing[] = 'position';
            }
            $name = $element['name'] ?? (is_array($element['item'] ?? null) ? ($element['item']['name'] ?? null) : null);
            if (empty($name)) {
                $missing[] = 'name';
            }
            // گوگل آدرس قدم آخر را اختیاری می‌داند
            if ($index !== $last && empty($element['item'])) {
                $missing[] = 'item';
            }
        }

        return $missing;
    }

    private static function clean(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
