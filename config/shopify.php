<?php

/*
| Every store connects through the merchant's own app from dev.shopify.com: its Client ID + Secret are entered in Sevof
| and stored per store (ShopifyConnectionController). Nothing is needed here except a public https APP_URL, because the
| panel shows merchants the App URL and Redirect URL below to paste into their app.
*/
return [
    'api_version' => env('SHOPIFY_API_VERSION', '2026-10'),

    // content: blog articles, pages and their SEO metafields (articles, past articles, SEO Doctor);
    // products: products and collections (product SEO, category SEO, catalog sync);
    // files: article images uploaded to Shopify Files and image alt texts.
    // After changing this list merchants have to add the new scopes to their app and reconnect.
    'scopes' => env('SHOPIFY_SCOPES', 'read_content,write_content,read_products,write_products,read_files,write_files'),

    // Merchants who only want blog publishing give their own app just these.
    'blog_scopes' => 'read_content,write_content',

    // App URL merchants enter for their own app. Same host as the redirect URI.
    'app_url' => env('SHOPIFY_APP_URL', rtrim((string) env('APP_URL'), '/').'/api/v1/shopify/entry'),

    'redirect_uri' => env('SHOPIFY_REDIRECT_URI', rtrim((string) env('APP_URL'), '/').'/api/v1/shopify/callback'),
    'webhook_uri' => env('SHOPIFY_WEBHOOK_URI', rtrim((string) env('APP_URL'), '/').'/api/shopify/webhooks'),

    // Name of the blog created when the store has none.
    'default_blog_title' => env('SHOPIFY_DEFAULT_BLOG', 'News'),

    'timeout' => 60,
    'image_cache_days' => 30,
    'max_products' => 250,
];
