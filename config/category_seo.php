<?php

return [
    // مدل حتماً باید در TokenUsageService::MODEL_PRICING باشد، وگرنه هزینه/کریدیت صفر ثبت می‌شود.
    'ai' => [
        'model' => env('CATEGORY_SEO_MODEL', 'gpt-4.1-mini'),
        'max_tokens' => (int) env('CATEGORY_SEO_MAX_TOKENS', 5000),
    ],

    'limits' => [
        'intro' => 350,
        'seo_title' => 60,
        'meta_description' => 155,
        'faq_max' => 5,
        'internal_links' => 8,
    ],

    // سقف دسته‌بندی در هر درخواست و سقف کوئری سرچ کنسول که به مدل داده می‌شود
    'max_terms' => 50,
    'queries_limit' => 15,

    // پلن رایگان: فقط برای امتحان کردن
    'free_limit' => 2,
];
