<?php

namespace App\Services\Shopify;

use App\Models\ShopifyConnection;
use App\Models\Site;

/**
 * SEO Doctor on a Shopify store: each storefront URL (product, collection, page, blog article) maps to
 * its Admin API resource, so the SEO title/description, image alt texts and the body text are changed
 * through the API instead of the WordPress plugin.
 *
 * Most themes render the <title> as "SEO title – Store name", so titles must leave room for that suffix.
 */
class ShopifySeoService
{
    /** first path segment of a storefront URL → resource kind */
    protected const KINDS = ['products' => 'product', 'collections' => 'collection', 'pages' => 'page', 'blogs' => 'article'];

    /** the body field of each kind */
    protected const CONTENT_FIELDS = ['product' => 'descriptionHtml', 'collection' => 'descriptionHtml', 'page' => 'body', 'article' => 'body'];

    protected const SEO_METAFIELDS = 'titleTag: metafield(namespace: "global", key: "title_tag") { value }
        descriptionTag: metafield(namespace: "global", key: "description_tag") { value }';

    public function connection(Site $site): ?ShopifyConnection
    {
        $connection = $site->shopifyConnection;

        return $connection?->isConnected() ? $connection : null;
    }

    /**
     * The resource behind a storefront URL, e.g. /products/blue-shirt, /fr/collections/summer,
     * /blogs/news/my-post. A product inside a collection (/collections/x/products/y) is the product.
     *
     * @return array{kind: string, id: string, blog?: string}|null null for the home page, search, cart and other theme pages
     */
    public static function target(string $url): ?array
    {
        $segments = array_values(array_filter(explode('/', (string) parse_url($url, PHP_URL_PATH)), fn ($s) => $s !== ''));
        $segments = array_map(fn ($s) => mb_strtolower(rawurldecode($s)), $segments);

        // Shopify Markets: /fr/… or /en-ca/… in front of the resource path
        if (isset($segments[0], $segments[1]) && preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $segments[0]) && isset(self::KINDS[$segments[1]])) {
            array_shift($segments);
        }

        // /collections/{c}/products/{p} is the product page
        if (($segments[0] ?? null) === 'collections' && ($segments[2] ?? null) === 'products' && isset($segments[3])) {
            return ['kind' => 'product', 'id' => $segments[3]];
        }

        $kind = self::KINDS[$segments[0] ?? ''] ?? null;

        if ($kind === 'article') {
            // /blogs/{blog} alone is the blog listing, /blogs/{blog}/tagged/… a tag page
            return isset($segments[2]) && $segments[2] !== 'tagged' && ! isset($segments[3])
                ? ['kind' => 'article', 'id' => $segments[2], 'blog' => $segments[1]]
                : null;
        }

        if ($kind === null || ! isset($segments[1]) || isset($segments[2]) || in_array($segments[1], ['all', 'vendors', 'types'], true)) {
            return null;
        }

        return ['kind' => $kind, 'id' => $segments[1]];
    }

    public static function contentField(string $kind): ?string
    {
        return self::CONTENT_FIELDS[$kind] ?? null;
    }

    /**
     * The resource's current state, in one shape for every kind.
     *
     * @param  array{kind: string, id: string, blog?: string}  $target
     * @return array{gid: string, name: string, seo_title: string, seo_description: string, content: ?string, contents: array<string, string>, images: list<array{id: ?string, url: string, alt: string}>}
     */
    public function read(ShopifyConnection $connection, array $target): array
    {
        $client = $this->client($connection);
        $handle = (string) $target['id'];
        $q = 'handle:'.json_encode($handle);

        $node = match ($target['kind']) {
            'product' => $client->query('query($q: String!) { products(first: 1, query: $q) { nodes {
                id handle title descriptionHtml seo { title description }
                media(first: 50) { nodes { id alt ... on MediaImage { image { url } } } }
            } } }', ['q' => $q])['products']['nodes'][0] ?? null,
            'collection' => $client->query('query($q: String!) { collections(first: 1, query: $q) { nodes {
                id handle title descriptionHtml seo { title description } image { url altText }
            } } }', ['q' => $q])['collections']['nodes'][0] ?? null,
            'page' => $client->query('query($q: String!) { pages(first: 1, query: $q) { nodes {
                id handle title body '.self::SEO_METAFIELDS.'
            } } }', ['q' => $q])['pages']['nodes'][0] ?? null,
            default => collect($client->query('query($q: String!) { articles(first: 10, query: $q) { nodes {
                id handle title body blog { handle } image { url altText } '.self::SEO_METAFIELDS.'
            } } }', ['q' => $q])['articles']['nodes'] ?? [])
                ->first(fn ($a) => ! isset($target['blog']) || mb_strtolower((string) data_get($a, 'blog.handle')) === $target['blog']),
        };

        if (! is_array($node) || mb_strtolower((string) ($node['handle'] ?? '')) !== $handle) {
            throw new ShopifyApiException('This page was not found in the Shopify store.', 404);
        }

        $images = [];

        if ($target['kind'] === 'product') {
            foreach ((array) data_get($node, 'media.nodes', []) as $media) {
                if (($url = data_get($media, 'image.url')) && ! empty($media['id'])) {
                    $images[] = ['id' => (string) $media['id'], 'url' => (string) $url, 'alt' => (string) ($media['alt'] ?? '')];
                }
            }
        } elseif ($url = data_get($node, 'image.url')) {
            $images[] = ['id' => null, 'url' => (string) $url, 'alt' => (string) data_get($node, 'image.altText', '')];
        }

        $field = self::CONTENT_FIELDS[$target['kind']];
        $content = (string) ($node[$field] ?? '');
        $hasSeoObject = in_array($target['kind'], ['product', 'collection'], true);

        return [
            'gid' => (string) $node['id'],
            'name' => (string) ($node['title'] ?? ''),
            'seo_title' => (string) ($hasSeoObject ? data_get($node, 'seo.title', '') : data_get($node, 'titleTag.value', '')),
            'seo_description' => (string) ($hasSeoObject ? data_get($node, 'seo.description', '') : data_get($node, 'descriptionTag.value', '')),
            'content' => $content,
            'contents' => [$field => $content],
            'images' => $images,
        ];
    }

    /**
     * Only the given fields change: seo_title, seo_description, the body field (descriptionHtml/body)
     * and image_alt (collection/article image). An empty seo value clears it, so the theme falls back
     * to the resource title/description.
     *
     * @param  array{kind: string, id: string, blog?: string}  $target
     */
    public function update(ShopifyConnection $connection, array $target, array $fields): void
    {
        if ($fields === []) {
            return;
        }

        $client = $this->client($connection);
        $entity = $this->read($connection, $target);
        $gid = $entity['gid'];
        $kind = $target['kind'];
        $body = self::CONTENT_FIELDS[$kind];
        $seo = array_intersect_key($fields, array_flip(['seo_title', 'seo_description']));

        if ($kind === 'product' || $kind === 'collection') {
            $input = ['id' => $gid];

            if (array_key_exists($body, $fields)) {
                $input['descriptionHtml'] = (string) $fields[$body];
            }

            if ($seo !== []) {
                $input['seo'] = [
                    'title' => (string) ($seo['seo_title'] ?? $entity['seo_title']),
                    'description' => (string) ($seo['seo_description'] ?? $entity['seo_description']),
                ];
            }

            if ($kind === 'collection' && array_key_exists('image_alt', $fields) && ($image = $entity['images'][0] ?? null)) {
                $input['image'] = ['src' => $image['url'], 'altText' => (string) $fields['image_alt']];
            }

            if (count($input) > 1) {
                $kind === 'product'
                    ? $client->updateProduct($input)
                    : $client->mutate('collectionUpdate', 'mutation($input: CollectionInput!) {
                        collectionUpdate(input: $input) { collection { id } userErrors { field message } }
                    }', ['input' => $input]);
            }

            return;
        }

        // pages and articles keep their SEO title/description in the global title_tag/description_tag metafields
        $input = [];
        $metafields = [];
        $clear = [];

        if (array_key_exists($body, $fields)) {
            $input['body'] = (string) $fields[$body];
        }

        foreach (['seo_title' => 'title_tag', 'seo_description' => 'description_tag'] as $field => $key) {
            if (! array_key_exists($field, $fields)) {
                continue;
            }

            $value = trim((string) $fields[$field]);
            $value === ''
                ? $clear[] = ['ownerId' => $gid, 'namespace' => 'global', 'key' => $key]
                : $metafields[] = ['namespace' => 'global', 'key' => $key, 'type' => 'single_line_text_field', 'value' => $value];
        }

        if ($metafields !== []) {
            $input['metafields'] = $metafields;
        }

        if ($kind === 'article' && array_key_exists('image_alt', $fields) && ($image = $entity['images'][0] ?? null)) {
            $input['image'] = ['url' => $image['url'], 'altText' => (string) $fields['image_alt']];
        }

        if ($input !== []) {
            $kind === 'page'
                ? $client->mutate('pageUpdate', 'mutation($id: ID!, $page: PageUpdateInput!) {
                    pageUpdate(id: $id, page: $page) { page { id } userErrors { field message } }
                }', ['id' => $gid, 'page' => $input])
                : $client->updateArticle($gid, $input);
        }

        if ($clear !== []) {
            $client->mutate('metafieldsDelete', 'mutation($metafields: [MetafieldIdentifierInput!]!) {
                metafieldsDelete(metafields: $metafields) { deletedMetafields { key } userErrors { field message } }
            }', ['metafields' => $clear]);
        }
    }

    /** Alt text of one product image (MediaImage GID). */
    public function updateProductImageAlt(ShopifyConnection $connection, string $mediaId, string $alt): void
    {
        $this->client($connection)->updateFileAlts([['id' => $mediaId, 'alt' => $alt]]);
    }

    protected function client(ShopifyConnection $connection): ShopifyClient
    {
        return new ShopifyClient($connection);
    }
}
