<?php

return [
    'crawler' => [
        'max_pages' => (int) env('SEOBOT_CRAWLER_MAX_PAGES', 8),
        'timeout' => (int) env('SEOBOT_CRAWLER_TIMEOUT', 15),
        'user_agent' => env('SEOBOT_CRAWLER_USER_AGENT', 'SeoBot/1.0 (+https://seobot.io)'),
         'max_nav_root_items' => 25,
    'max_nav_children_per_node' => 8,
    'max_nav_deep_children' => 5,
    'max_nav_total_items' => 45,
    'max_extra_urls_per_group' => 3,
    'max_extra_urls_total' => 25,
    'connect_timeout' => 8,
    // Storefront password for Shopify stores still in development ("Restrict access with password").
    // shortcut: one password for every store, move to a per-site setting when real customers need it.
    'shopify_storefront_password' => env('CRAWLER_SHOPIFY_STOREFRONT_PASSWORD'),
    ],

    // SEO Doctor: full-site scan (free)
    'audit' => [
        // finalize reads every page into memory at once; past ~2000 pages it must be chunked first
        'max_pages' => (int) env('SEVOF_AUDIT_MAX_PAGES', 2000),
        // ready-made sizes; the user can also type any number between min_pages and the cap. Above free_max_pages needs a paid plan
        'scan_sizes' => [20, 50, 500],
        'min_pages' => 10,
        'free_max_pages' => 50,
        'user_agent' => env('SEVOF_AUDIT_USER_AGENT', 'Mozilla/5.0 (compatible; SevofAuditBot/1.0; +https://sevof.com)'),
        'robots_token' => 'SevofAuditBot',
        // a page that takes 12 s to answer effectively doesn't open for Google either
        'timeout' => 12,
        'connect_timeout' => 6,
        'concurrency' => 4, // pages fetched at once (one by one when the site asks for a Crawl-delay)
        'max_crawl_minutes' => 15, // crawl budget; then the pages read so far are analysed (big scans: +1 min per 60 pages, up to 45)
        'fail_streak_stop' => 12, // this many unanswered pages in a row = the site refuses us; the crawl stops
        'delay_ms' => (int) env('SEVOF_AUDIT_DELAY_MS', 300), // default gap between requests; a larger site Crawl-delay wins
        'max_crawl_delay' => 5,
        'max_images' => 300,
        'max_external_links' => 200,
        'batch_seconds' => 150,
        'keep_audits' => 5,
    ],

    // Direct OpenAI (no regional proxy). The `gapgpt` DB table is the key pool for chat calls:
    // insert rows with base_url = https://api.openai.com/v1 and your OpenAI keys.
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1/'),
        'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
    ],

    // Image generation (OpenAiClient); falls back to the main OpenAI key.
    'openai_image' => [
        'api_key' => env('OPENAI_IMAGE_API_KEY', env('OPENAI_API_KEY')),
    ],

    'openai_analyze' => [
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1/'),
        'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
    ],

   'google' => [

    /*
    |--------------------------------------------------------------------------
    | Google OAuth
    |--------------------------------------------------------------------------
    */

    'client_id' => env('GOOGLE_CLIENT_ID'),

    'client_secret' => env('GOOGLE_CLIENT_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Google Search Console OAuth
    |--------------------------------------------------------------------------
    */

    'search_console_client_id' => env('GOOGLE_SEARCH_CONSOLE_CLIENT_ID'),

    'search_console_client_secret' => env('GOOGLE_SEARCH_CONSOLE_CLIENT_SECRET'),

    'search_console_redirect_uri' => env(
        'GOOGLE_SEARCH_CONSOLE_REDIRECT_URI'
    ),
],
    "justserp" => [
        "api_key" => env('JUSTSERP_API_KEY'),
    ],

    // USD value of one credit (after the AI cost multiplier); plan credit limits use this unit.
    'credit_value_usd' => (float) env('SEVOF_CREDIT_VALUE_USD', 0.01),

    'subscription' => [
        'free_plan_slug' => env('SEOBOT_FREE_PLAN_SLUG', 'free'),
        'free_token_limit' => (int) env('SEOBOT_FREE_TOKEN_LIMIT', 100000),
        'free_site_limit' => (int) env('SEOBOT_FREE_SITE_LIMIT', 1),
        'free_article_limit' => (int) env('SEOBOT_FREE_ARTICLE_LIMIT', 5),
        'default_subscription_days' => (int) env('SEOBOT_DEFAULT_SUBSCRIPTION_DAYS', 30),
        'paid_subscription_days' => (int) env('SEOBOT_PAID_SUBSCRIPTION_DAYS', 30),
        // Paid plans allow a few articles more than advertised per month (e.g. Pro: 30 → 34) for retries
        'article_limit_grace' => (int) env('SEOBOT_ARTICLE_LIMIT_GRACE', 4),
    ],

    // Limited-time sale (e.g. Black Friday): banner + countdown + per-plan period discounts.
    // Off unless SEVOF_SALE_STARTS_AT and SEVOF_SALE_ENDS_AT are set; times are in the given timezone.
    'campaign' => [
        'title' => env('SEVOF_SALE_TITLE', 'Limited-time sale'),
        'timezone' => env('SEVOF_SALE_TIMEZONE', 'UTC'),
        'starts_at' => env('SEVOF_SALE_STARTS_AT'),
        'ends_at' => env('SEVOF_SALE_ENDS_AT'),
        // true = rolling daily countdown: ends_at is ignored and the sale always ends at midnight today
        'daily' => (bool) env('SEVOF_SALE_DAILY', false),
        'extended' => (bool) env('SEVOF_SALE_EXTENDED', false), // "extended, last chance" banner
        'months' => [12, 6], // periods the banner highlights
        // public discount code shown on the sale banner (a row in discounts), optional
        'code' => env('SEVOF_SALE_CODE'),
        // percent off the plan's base price per slug and period (months); outside the sale the plans table applies
        'discounts' => [],
    ],
];
