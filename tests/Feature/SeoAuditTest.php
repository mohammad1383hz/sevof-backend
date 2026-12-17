<?php

namespace Tests\Feature;

use App\Exceptions\SeoFixSkippedException;
use App\Jobs\RunSeoAuditJob;
use App\Jobs\SeoAuditFixJob;
use App\Models\SeoAudit;
use App\Models\SeoAuditIssue;
use App\Models\SeoAuditPage;
use App\Models\Site;
use App\Models\SiteConnection;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WordpressArticle;
use App\Services\AI\ArticleWriterService;
use App\Services\SeoAudit\IssueCatalog;
use App\Services\SeoAudit\PageAnalyzer;
use App\Services\SeoAudit\RobotsTxt;
use App\Services\SeoAudit\SeoAuditFixService;
use App\Services\SeoAudit\SeoAuditService;
use App\Services\SeoAudit\SeoAutoFixService;
use App\Services\SubscriptionService;
use App\Services\Wp\ArticlePublishService;
use App\Services\Wp\PastPostsService;
use App\Services\Wp\SiteSeoService;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SeoAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // DNS ساختگی: هر نامی به یک IP عمومی؛ تست‌های SSRF نام‌های داخلی خودشان را تعریف می‌کنند
        PublicUrl::resolveUsing(fn (string $host) => match (true) {
            in_array($host, ['localhost', 'internal.shop.ir'], true) => ['127.0.0.1'],
            $host === 'mixed.shop.ir' => ['93.184.216.34', '10.0.0.7'],
            default => ['93.184.216.34'],
        });

        // config:cache با env=production روی این تست اثر می‌ذاره؛ هیچ‌وقت روی دیتابیس واقعی migrate نکن
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            $this->markTestSkipped('needs sqlite :memory: (run with APP_CONFIG_CACHE pointing to a missing file)');
        }

        // فقط جدول‌های همین قابلیت؛ همه‌ی migrationهای پروژه روی sqlite اجرا نمی‌شن
        $this->artisan('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_07_04_000001_update_users_for_seobot.php',
            'database/migrations/2026_07_04_000003_create_sites_table.php',
            'database/migrations/2026_11_21_100000_create_seo_audits_tables.php',
            'database/migrations/2026_11_21_200000_add_advice_to_seo_audit_issues.php',
            'database/migrations/2026_11_23_100000_add_autofix_to_seo_audits.php',
            'database/migrations/2026_11_28_000001_create_seo_ai_answers_table.php',
        ]]);

        foreach (['users', 'sites'] as $table) {
            if (! Schema::hasColumn($table, 'token')) {
                Schema::table($table, fn ($t) => $t->string('token')->nullable());
            }
        }

        Schema::table('sites', fn ($t) => $t->softDeletes());

        Schema::create('site_connections', function ($t) {
            $t->id();
            $t->foreignId('site_id');
            $t->string('status')->nullable();
            $t->string('wp_url')->nullable();
            $t->string('plugin_version')->nullable();
            $t->string('wp_version')->nullable();
            $t->string('api_key')->nullable();
            $t->string('client_id')->nullable();
            $t->text('client_secret')->nullable();
            $t->boolean('uses_relay')->default(false);
            $t->timestamp('last_health_check_at')->nullable();
            $t->string('last_health_status')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
        });

        Schema::create('site_connection_logs', function ($t) {
            $t->id();
            $t->foreignId('site_id');
            $t->string('event');
            $t->text('message')->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('site_wordpress_articles', function ($t) {
            $t->id();
            $t->string('token')->nullable();
            $t->foreignId('site_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->string('url')->nullable();
            $t->string('title')->nullable();
            $t->boolean('editable')->nullable();
            $t->string('not_editable_reason')->nullable();
            $t->boolean('managed')->nullable();
            $t->timestamp('modified_at')->nullable();
            $t->timestamps();
        });

        Schema::create('site_products', function ($t) {
            $t->id();
            $t->foreignId('site_id');
            $t->string('url')->nullable();
            $t->timestamps();
        });

        Schema::create('shopify_connections', function ($t) {
            $t->id();
            $t->foreignId('site_id');
            $t->string('shop_domain')->nullable();
            $t->string('shop_url')->nullable();
            $t->text('access_token')->nullable();
            $t->string('status')->default('connected');
            $t->timestamps();
        });
    }

    public function test_robots_txt_longest_rule_wins_and_own_group_is_used(): void
    {
        $robots = new RobotsTxt("User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\nDisallow: /*?s=\nCrawl-delay: 2\nSitemap: https://x.ir/sitemap.xml\n\nUser-agent: OtherBot\nDisallow: /", 'SevofAuditBot');

        $this->assertFalse($robots->allows('https://x.ir/wp-admin/options.php'));
        $this->assertTrue($robots->allows('https://x.ir/wp-admin/admin-ajax.php'));
        $this->assertFalse($robots->allows('https://x.ir/page?s=test'));
        $this->assertTrue($robots->allows('https://x.ir/blog/post'));
        $this->assertSame(2.0, $robots->crawlDelay);
        $this->assertSame(['https://x.ir/sitemap.xml'], $robots->sitemaps);
        $this->assertFalse($robots->blocksEverything());

        $this->assertTrue((new RobotsTxt("User-agent: *\nDisallow: /", 'SevofAuditBot'))->blocksEverything());
        $this->assertFalse((new RobotsTxt("User-agent: *\nDisallow: /\n\nUser-agent: SevofAuditBot\nAllow: /", 'SevofAuditBot'))->allows('https://x.ir/a') === false);
    }

    public function test_page_analyzer_finds_on_page_issues(): void
    {
        $html = <<<'HTML'
<html><head><title>كوتاه</title><title>دیگر</title>
<link rel="canonical" href="https://x.ir/a"><link rel="canonical" href="https://x.ir/b">
<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"گوشی"}</script>
<script type="application/ld+json">{bad json</script>
<script type="application/ld+json">{"@type":"BreadcrumbList","itemListElement":[{"@type":"ListItem","name":"خانه"}]}</script>
</head><body class="single-product">
<h1>اول</h1><h1>دوم</h1><h2></h2><h4>پرش</h4>
<img src="/a.jpg"><img src="/b.png" alt="ب" width="10" height="10"><img src="http://cdn.x.ir/c.jpg" alt="">
<a href="https://other.com/x">خارجی</a>
</body></html>
HTML;
        $analyzer = new PageAnalyzer;
        $data = $analyzer->analyze('https://x.ir/Product_Page', $html);
        $issues = $analyzer->issues('https://x.ir/Product_Page', $data, strlen($html), 2000, false);

        foreach (['title_short', 'title_multiple', 'meta_desc_missing', 'h1_multiple', 'heading_empty', 'heading_skip', 'thin_content', 'og_missing',
            'canonical_multiple', 'viewport_missing', 'lang_missing', 'mixed_content', 'slow_page', 'url_bad_format', 'no_internal_outlinks',
            'img_alt_missing', 'img_no_dimensions', 'schema_invalid', 'schema_product_incomplete', 'schema_breadcrumb_incomplete'] as $code) {
            $this->assertArrayHasKey($code, $issues, $code);
        }

        $this->assertArrayNotHasKey('schema_product_missing', $issues);
        $this->assertSame(2, $issues['img_alt_missing']['count']);
        $this->assertContains('offers', $issues['schema_product_incomplete']['missing']);
        $this->assertContains('position', $issues['schema_breadcrumb_incomplete']['missing']);
        // «ك» عربی در عنوان (چون صفحه فارسی است: «گ» در متن)
        $this->assertSame(['title'], $issues['arabic_chars']['fields'] ?? null);
    }

    public function test_full_crawl_detects_cross_page_issues_and_scores(): void
    {
        config(['seobot.audit.delay_ms' => 0, 'seobot.crawler.relay.enabled' => false]);
        $long = str_repeat('متن کامل و مفید درباره‌ی موضوع ', 80);
        $page = fn (string $title, string $links, string $extra = '') => "<html lang=\"fa\"><head><title>{$title}</title><meta name=\"description\" content=\"توضیح\"><meta name=\"viewport\" content=\"width=device-width\"></head><body><h1>{$title}</h1><p>{$long}</p>{$links}{$extra}</body></html>";
        $html = ['Content-Type' => 'text/html; charset=utf-8'];

        Http::fake([
            'https://shop.ir/robots.txt' => Http::response("User-agent: *\nDisallow: /private\nSitemap: https://shop.ir/sitemap.xml", 200, ['Content-Type' => 'text/plain']),
            'https://shop.ir/sitemap.xml' => Http::response('<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://shop.ir/</loc></url><url><loc>https://shop.ir/orphan</loc></url><url><loc>https://shop.ir/old</loc></url></urlset>', 200, ['Content-Type' => 'application/xml']),
            'http://shop.ir/' => Http::response('', 301, ['Location' => 'https://shop.ir/']),
            'https://www.shop.ir/' => Http::response('', 301, ['Location' => 'https://shop.ir/']),
            'https://shop.ir/sevof-check-*' => Http::response('nf', 404, $html),
            'https://shop.ir/' => Http::response($page('فروشگاه اینترنتی لوازم خانگی با ارسال سریع', '<a href="/a">a</a><a href="/b">b</a><a href="/old">old</a><a href="/missing">m</a><a href="/private/x">p</a>'), 200, $html),
            'https://shop.ir/a' => Http::response($page('عنوان تکراری برای صفحه‌های مختلف این سایت', '<a href="/">home</a>'), 200, $html),
            'https://shop.ir/b' => Http::response($page('عنوان تکراری برای صفحه‌های مختلف این سایت', '<a href="/">home</a><a href="/a">a</a>', '<img src="/big.jpg" alt="x" width="100" height="100">'), 200, $html),
            'https://shop.ir/old' => Http::response('', 301, ['Location' => 'https://shop.ir/old2']),
            'https://shop.ir/old2' => Http::response('', 301, ['Location' => 'https://shop.ir/a']),
            'https://shop.ir/missing' => Http::response('nf', 404, $html),
            'https://shop.ir/orphan' => Http::response($page('صفحه‌ای که هیچ لینک داخلی ورودی از سایت ندارد', '<a href="/">home</a>'), 200, $html),
            'https://shop.ir/big.jpg' => Http::response(str_repeat('x', 250000), 200, ['Content-Type' => 'image/jpeg']),
            '*' => Http::response('', 404),
        ]);

        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        Bus::fake();
        $service = app(SeoAuditService::class);
        $audit = $service->start($site);

        $live = null;
        for ($i = 0; $i < 10 && $service->step($audit->refresh()); $i++) {
            $live = $audit->refresh()->summary['live'] ?? $live;
        }
        // شمارنده‌های زنده‌ی حین اسکن
        $this->assertGreaterThan(0, $live['error'] ?? 0);
        $this->assertSame(1, $live['broken'] ?? null);

        $audit->refresh();
        $this->assertSame(SeoAudit::STATUS_DONE, $audit->status, (string) $audit->error);
        $codes = $audit->issues()->with('page')->get()->map(fn ($i) => $i->code.'@'.($i->page?->url ?? 'site'))->all();

        foreach ([
            'title_duplicate@https://shop.ir/a', 'title_duplicate@https://shop.ir/b', 'meta_desc_duplicate@https://shop.ir/a',
            'redirect_chain@https://shop.ir/old', 'internal_redirect_link@https://shop.ir/old', 'sitemap_bad_url@https://shop.ir/old',
            'page_4xx@https://shop.ir/missing', 'orphan_page@https://shop.ir/orphan', 'img_heavy@https://shop.ir/b',
            'img_old_format@https://shop.ir/b', 'meta_desc_short@https://shop.ir/a', 'schema_org_missing@https://shop.ir/',
        ] as $expected) {
            $this->assertContains($expected, $codes, $expected);
        }

        // robots.txt رعایت شد
        $this->assertFalse(collect(Http::recorded())->contains(fn ($pair) => str_contains($pair[0]->url(), '/private')));
        $this->assertNotContains('site_robots_missing@site', $codes);
        $this->assertNotContains('site_http_not_redirected@site', $codes);
        $this->assertNotContains('site_www_duplicate@site', $codes);
        $this->assertGreaterThan(0, $audit->score);
        $this->assertLessThan(100, $audit->score);

        // داده‌های زنده‌ی حین اسکن و خلاصه‌ی نهایی
        $summary = $audit->summary;
        $this->assertArrayNotHasKey('live', $summary);
        $this->assertSame(1, $summary['images_checked']);
        $this->assertSame(1, $summary['broken_pages']);
        $this->assertSame(1, $summary['redirected_pages']);
        $this->assertSame(array_keys(IssueCatalog::CATEGORIES), array_keys($summary['category_scores']));
        $this->assertLessThan(100, $summary['category_scores']['content']);
        $this->assertGreaterThanOrEqual($audit->score, min($summary['category_scores']));

        // فهرست لینک‌ها بعد از تحلیل نگه داشته نمی‌شود؛ بقیه‌ی داده (برای رفع) می‌ماند
        $home = $audit->pages()->where('url', 'https://shop.ir/')->first();
        $this->assertArrayNotHasKey('internal_links', $home->data);
        $this->assertArrayNotHasKey('external_links', $home->data);
        $this->assertArrayHasKey('excerpt', $home->data);

        // تصویر فقط از ابتدا خوانده می‌شود
        Http::assertSent(fn ($request) => $request->url() === 'https://shop.ir/big.jpg' && str_starts_with($request->header('Range')[0] ?? '', 'bytes=0-'));
    }

    public function test_fix_transforms_change_only_what_they_should(): void
    {
        $fixes = app(SeoAuditFixService::class);
        $content = '<!-- wp:heading {"level":1} --><h1 class="x">تیتر</h1><!-- /wp:heading --><p>علي و كتاب <a href="/علي">لینک</a></p>[gallery ids="ي"]'
            .'<img src="https://x.ir/wp-content/uploads/a-300x200.jpg" alt=""><img src="/b.jpg" alt="قبلی"><img alt src="/c.jpg" width="300">';

        [$h1] = $fixes->transform('h1_demote', ['count' => 1], $content, []);
        $this->assertStringContainsString('<!-- wp:heading {"level":2} --><h2 class="x">تیتر</h2>', $h1);

        [$arabic, $meta] = $fixes->transform('arabic_chars', ['meta' => ['meta_title' => []]], $content, ['meta_title' => 'كتاب', 'meta_description' => 'ي']);
        $this->assertStringContainsString('علی و کتاب', $arabic);
        $this->assertStringContainsString('href="/علي"', $arabic);
        $this->assertStringContainsString('[gallery ids="ي"]', $arabic);
        $this->assertSame(['meta_title' => 'کتاب'], $meta);

        [$alts] = $fixes->transform('image_alt', ['alts' => [
            ['key' => SeoAuditFixService::imageKey('/wp-content/uploads/a.jpg'), 'alt' => 'یخچال "ساید"'],
            ['key' => '/b.jpg', 'alt' => 'نباید جایگزین شود'],
            ['key' => '/c.jpg', 'alt' => 'سوم'],
        ]], $content, []);
        $this->assertStringContainsString('<img src="https://x.ir/wp-content/uploads/a-300x200.jpg" alt="یخچال &quot;ساید&quot;">', $alts);
        $this->assertStringContainsString('alt="قبلی"', $alts);
        $this->assertStringContainsString('<img alt="سوم" src="/c.jpg" width="300">', $alts);

        [$sized] = $fixes->transform('image_dimensions', ['dimensions' => [['key' => '/c.jpg', 'width' => 1200, 'height' => 800]]], $content, []);
        $this->assertMatchesRegularExpression('/<img height="200" alt src="\/c.jpg" width="300">/', $sized);

        [$same, $metaChange] = $fixes->transform('meta_title', ['value' => 'عنوان'], $content, ['meta_title' => 'عنوان', 'meta_description' => '']);
        $this->assertSame($content, $same);
        $this->assertSame([], $metaChange);
    }

    public function test_detection_is_free_but_fixing_needs_credit(): void
    {
        Bus::fake();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('hasAvailableCredit')->andReturn(false);
            $mock->shouldReceive('getActiveSubscription')->andReturn(null);
            $mock->shouldReceive('hasActivePaidPlan')->andReturn(false);
        });

        $this->actingAs($other, 'sanctum')->postJson("/api/v1/sites/{$site->token}/seo-audit")->assertForbidden();

        $this->actingAs($user, 'sanctum')->postJson("/api/v1/sites/{$site->token}/seo-audit")->assertStatus(202)->assertJsonPath('data.status', 'queued');
        Bus::assertDispatched(RunSeoAuditJob::class);

        $audit = SeoAudit::first();
        $audit->update(['status' => SeoAudit::STATUS_DONE, 'score' => 70]);
        $audit->issues()->create(['code' => 'title_missing', 'category' => 'content', 'severity' => 'error']);

        $this->getJson("/api/v1/sites/{$site->token}/seo-audit")->assertOk()
            ->assertJsonPath('data.audit.score', 70)
            ->assertJsonPath('data.can_fix', false)
            ->assertJsonPath('data.domain', 'shop.ir')
            ->assertJsonPath('data.groups.0.code', 'title_missing')
            ->assertJsonPath('data.groups.0.ai', true);

        $this->postJson("/api/v1/sites/{$site->token}/seo-audit/fix", ['code' => 'title_missing'])->assertStatus(402)->assertJsonPath('code', 'no_credit');

        $issueId = $audit->issues()->value('id');
        $this->postJson("/api/v1/sites/{$site->token}/seo-audit/issues/{$issueId}/advice")->assertStatus(402)->assertJsonPath('code', 'no_credit');
    }

    public function test_ai_advice_is_saved_for_any_issue(): void
    {
        Bus::fake();
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://shop.ir/', 'max_pages' => 10]);
        $page = $audit->pages()->create(['url' => 'https://shop.ir/old', 'url_hash' => sha1('o'), 'status_code' => 301, 'final_url' => 'https://shop.ir/new']);
        $issue = $audit->issues()->create(['seo_audit_page_id' => $page->id, 'code' => 'redirect_chain', 'category' => 'technical', 'severity' => 'warning', 'details' => ['chain' => [['url' => 'https://shop.ir/old', 'status' => 301]]]]);

        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('hasAvailableCredit')->andReturn(true);
            $mock->shouldReceive('hasActivePaidPlan')->andReturn(false);
        });
        $this->mock(ArticleWriterService::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->withArgs(fn (...$args) => str_contains($args[2] ?? '', 'https://shop.ir/old'))->andReturn([
                'summary' => 'آدرس قدیمی دو بار ریدایرکت می‌شود.',
                'impact' => 'medium',
                'steps' => ['افزونه‌ی Redirection را باز کنید', ' ', 'مقصد را /new بگذارید'],
                'code' => 'Redirect 301 /old /new',
                'code_language' => 'htaccess',
            ]);
        });

        $this->actingAs($user, 'sanctum')->postJson("/api/v1/sites/{$site->token}/seo-audit/issues/{$issue->id}/advice")->assertStatus(202);
        $this->assertSame('generating', $issue->refresh()->advice['status']);

        (new SeoAuditFixJob($issue->id, 'advise'))->handle(app(SeoAuditFixService::class));

        $advice = $issue->refresh()->advice;
        $this->assertSame('ready', $advice['status']);
        $this->assertSame(['افزونه‌ی Redirection را باز کنید', 'مقصد را /new بگذارید'], $advice['steps']);
        $this->assertSame('htaccess', $advice['code_language']);
        $this->getJson("/api/v1/sites/{$site->token}/seo-audit/issues?code=redirect_chain")->assertOk()->assertJsonPath('data.0.advice.status', 'ready');
    }

    public function test_fix_generate_apply_and_revert_through_wordpress(): void
    {
        Bus::fake();

        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        $connection = SiteConnection::forceCreate(['site_id' => $site->id, 'status' => 'connected', 'wp_url' => 'https://shop.ir']);
        $post = WordpressArticle::create(['site_id' => $site->id, 'wp_post_id' => 42, 'url' => 'https://shop.ir/%D9%BE%D8%B3%D8%AA/', 'title' => 'پست', 'editable' => true, 'managed' => false]);
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://shop.ir/', 'max_pages' => 10]);
        $page = $audit->pages()->create(['url' => 'https://shop.ir/پست', 'url_hash' => sha1('x'), 'status_code' => 200]);
        $issue = $audit->issues()->create(['seo_audit_page_id' => $page->id, 'code' => 'h1_multiple', 'category' => 'structure', 'severity' => 'warning']);

        $remote = ['content' => '<h1>الف</h1><p>متن</p>', 'modified' => '2026-01-01 00:00:00', 'editable' => true, 'seo' => ['plugin' => 'yoast', 'meta_title' => '', 'meta_description' => '']];
        $updates = [];
        $posts = $this->mock(PastPostsService::class, function ($mock) use ($connection, &$remote, &$updates) {
            $mock->shouldReceive('connection')->andReturn($connection);
            $mock->shouldReceive('fetch')->andReturnUsing(fn () => $remote);
            $mock->shouldReceive('update')->andReturnUsing(function ($c, $id, $payload) use (&$remote, &$updates) {
                $updates[] = [$id, $payload];
                $remote['content'] = $payload['content'];
                $remote['modified'] = '2026-01-02 00:00:0'.count($updates);

                return ['ok' => true, 'body' => ['modified' => $remote['modified']]];
            });
        });
        $this->mock(SubscriptionService::class, fn ($mock) => $mock->shouldReceive('hasAvailableCredit')->andReturn(true));
        $fixes = app(SeoAuditFixService::class);

        $this->assertSame('wp_post', $fixes->availability($issue->load('page'), $site)['via']);
        $this->assertSame(['queued' => 1, 'skipped' => 0], $fixes->queue($site, [$issue]));

        $fixes->generate($issue->refresh());
        $this->assertSame('ready', $issue->refresh()->fix_status);
        $this->assertSame([], $updates, 'نباید قبل از تأیید کاربر چیزی روی سایت نوشته شود');

        $fixes->apply($issue);
        $this->assertSame('applied', $issue->refresh()->fix_status);
        $this->assertSame([42, ['content' => '<h2>الف</h2><p>متن</p>', 'expected_modified' => '2026-01-01 00:00:00']], $updates[0]);

        $fixes->revert($issue);
        $this->assertSame('reverted', $issue->refresh()->fix_status);
        $this->assertSame('<h1>الف</h1><p>متن</p>', $updates[1][1]['content']);
        $this->assertSame('2026-01-02 00:00:01', $updates[1][1]['expected_modified']);
    }

    public function test_basic_issues_explain_why_the_site_name_is_not_found(): void
    {
        $service = app(SeoAuditService::class);
        $home = new SeoAuditPage(['url' => 'https://shop.ir/', 'status_code' => 200, 'data' => [
            'title_tags' => ['خانه'], 'title' => 'خانه', 'meta_description' => 'یک سایت دیگر با وردپرس', 'robots' => 'noindex, nofollow', 'x_robots' => '',
            'schema' => ['types' => []], 'icon' => false,
        ]]);
        $wp = ['search_visible' => false, 'blogname' => 'فروشگاه نور', 'tagline_is_default' => true, 'seo_plugin' => null, 'essentials_enabled' => false, 'permalink_structure' => '', 'has_site_icon' => false];

        $issues = $service->basicIssues($home, $wp, 'https://shop.ir');

        foreach (['site_search_hidden', 'site_tagline_default', 'home_title_weak', 'site_name_missing', 'site_icon_missing', 'no_seo_plugin', 'plain_permalinks'] as $code) {
            $this->assertArrayHasKey($code, $issues, $code);
        }
        $this->assertSame('فروشگاه نور', $issues['home_title_weak']['brand']);

        // سایت سالم: هیچ‌کدام
        $home->data = ['title_tags' => ['فروشگاه نور | لوازم خانگی'], 'title' => 'فروشگاه نور | لوازم خانگی', 'meta_description' => 'خرید آنلاین', 'robots' => '', 'x_robots' => '', 'schema' => ['types' => ['WebSite']], 'icon' => true];
        $this->assertSame([], $service->basicIssues($home, ['search_visible' => true, 'blogname' => 'فروشگاه نور', 'seo_plugin' => 'yoast', 'permalink_structure' => '/%postname%/'], 'https://shop.ir'));
    }

    public function test_seo_plugin_settings_left_by_a_previous_operator_become_issues(): void
    {
        $service = app(SeoAuditService::class);

        $issues = $service->seoPluginConfigIssues([
            'active_plugins' => ['yoast', 'rank_math'], 'noindex' => ['product'], 'thin_archives' => ['author'],
            'sitemap' => false, 'org_missing' => true, 'breadcrumbs' => false,
        ]);
        $this->assertSame(['site_seo_plugins_conflict', 'site_seo_plugin_noindex', 'site_seo_plugin_sitemap_off', 'site_seo_plugin_org_missing', 'site_seo_plugin_thin_archives', 'site_seo_plugin_breadcrumbs_off'], array_keys($issues));
        $this->assertSame(['product'], $issues['site_seo_plugin_noindex']['types']);
        foreach (array_keys($issues) as $code) {
            $this->assertNotEmpty(IssueCatalog::get($code), $code);
        }

        // افزونه‌ی قدیمی (بدون seo_config) یا تنظیمات سالم: هیچ ایرادی
        $this->assertSame([], $service->seoPluginConfigIssues([]));
        $this->assertSame([], $service->seoPluginConfigIssues(['active_plugins' => ['yoast'], 'noindex' => [], 'thin_archives' => [], 'sitemap' => true, 'org_missing' => false, 'breadcrumbs' => true]));
    }

    public function test_one_click_agent_fixes_everything_verifies_and_reverts(): void
    {
        Bus::fake();
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        SiteConnection::forceCreate(['site_id' => $site->id, 'status' => 'connected', 'wp_url' => 'https://shop.ir', 'plugin_version' => '1.1.0']);
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'score' => 40, 'start_url' => 'https://shop.ir/', 'max_pages' => 10,
            'site_checks' => ['wp' => ['blogname' => 'نور', 'seo_plugin' => null]]]);
        $home = $audit->pages()->create(['url' => 'https://shop.ir/', 'url_hash' => sha1('h'), 'status_code' => 200, 'depth' => 0, 'data' => ['title' => 'خانه', 'excerpt' => 'لوازم خانگی']]);
        $about = $audit->pages()->create(['url' => 'https://shop.ir/about', 'url_hash' => sha1('a'), 'status_code' => 200, 'depth' => 1, 'data' => ['title' => 'درباره', 'excerpt' => 'درباره‌ی ما']]);
        $hidden = $audit->issues()->create(['code' => 'site_search_hidden', 'category' => 'technical', 'severity' => 'error']);
        $audit->issues()->create(['seo_audit_page_id' => $home->id, 'code' => 'home_title_weak', 'category' => 'content', 'severity' => 'error']);
        $short = $audit->issues()->create(['seo_audit_page_id' => $home->id, 'code' => 'title_short', 'category' => 'content', 'severity' => 'warning']);
        $audit->issues()->create(['seo_audit_page_id' => $about->id, 'code' => 'meta_desc_missing', 'category' => 'content', 'severity' => 'warning']);
        $manual = $audit->issues()->create(['seo_audit_page_id' => $about->id, 'code' => 'redirect_chain', 'category' => 'technical', 'severity' => 'warning']);

        $calls = [];
        $this->mock(SiteSeoService::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('connection')->andReturnUsing(fn ($site) => $site->connection);
            $mock->shouldReceive('outdated')->andReturn(false);
            $mock->shouldReceive('status')->andReturn(['search_visible' => false, 'seo_plugin' => null, 'blogname' => 'نور']);
            $mock->shouldReceive('meta')->andReturnUsing(fn ($c, $url) => ['type' => str_ends_with($url, '.ir/') ? 'home' : 'post', 'title' => 'x', 'meta_title' => '', 'meta_description' => '']);
            $mock->shouldReceive('update')->andReturnUsing(function ($c, $values) use (&$calls) {
                $calls[] = ['update', $values];

                return ['previous' => ['search_visible' => false]];
            });
            $mock->shouldReceive('putMeta')->andReturnUsing(function ($c, $url, $values) use (&$calls) {
                $calls[] = ['putMeta', $url, $values];

                return ['previous' => array_map(fn () => '', $values)];
            });
        });
        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('hasAvailableCredit')->andReturn(true);
            $mock->shouldReceive('getActiveSubscription')->andReturn(\Mockery::mock(Subscription::class)->shouldReceive('remainingCredit')->andReturn(100.0)->getMock());
            $mock->shouldReceive('hasActivePaidPlan')->andReturn(false);
        });
        $this->mock(ArticleWriterService::class, function ($mock) {
            $mock->shouldReceive('chat')->andReturnUsing(fn (...$args) => ['value' => str_contains($args[1] ?? '', 'صفحه‌ی اصلی') ? 'نور | فروش آنلاین لوازم خانگی' : 'توضیح درباره‌ی فروشگاه نور']);
        });
        $agent = app(SeoAutoFixService::class);

        $plan = $agent->plan($audit);
        $this->assertSame(3, $plan['total'], 'دو ایراد عنوان صفحه‌ی اصلی یک تغییرند');
        $this->assertSame(1, $plan['manual']);
        $this->assertSame(['site_visibility', 'meta_title', 'meta_description'], array_column($plan['steps'], 'type'));

        $agent->start($audit);
        $this->assertNull($agent->runBatch($audit->refresh()));

        $state = $audit->refresh()->autofix;
        $this->assertSame('verifying', $state['status'], json_encode($state['log'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(3, $state['done']);
        $this->assertSame(0, $state['failed']);
        $this->assertNotNull($state['verify_audit_id']);
        $this->assertSame(['update', ['search_visible' => true]], $calls[0]);
        $this->assertSame(['putMeta', 'https://shop.ir/', ['meta_title' => 'نور | فروش آنلاین لوازم خانگی']], $calls[1]);
        $this->assertSame('applied', $short->refresh()->fix_status, 'ایراد هم‌خانواده با همان تغییر رفع شد');
        $this->assertNull($manual->refresh()->fix_status);

        $agent->revertAll($audit);
        $this->assertSame('reverted', $audit->refresh()->autofix['status']);
        $this->assertSame('reverted', $hidden->refresh()->fix_status);
        $this->assertNull($short->refresh()->fix_status, 'بعد از برگرداندن دوباره باز می‌شود');
        $this->assertContains(['update', ['search_visible' => false]], $calls);
    }

    public function test_plugin_reads_never_share_a_signature_second_and_replays_are_retried(): void
    {
        // امضای افزونه query را نمی‌پوشاند؛ دو GET بی‌بدنه در یک ثانیه امضای یکسان دارند و دومی 409 می‌گیرد
        $seconds = [];
        $answers = [
            ['ok' => false, 'status_code' => 409, 'body' => ['code' => 'sevof_replay_detected']],
            ['ok' => true, 'body' => ['type' => 'post', 'meta_title' => 'الف']],
            ['ok' => true, 'body' => ['type' => 'post', 'meta_title' => 'ب']],
            ['ok' => false, 'status_code' => 404, 'body' => ['code' => 'sevof_unresolvable']],
        ];
        $publisher = $this->mock(ArticlePublishService::class, function ($mock) use (&$seconds, &$answers) {
            $mock->shouldReceive('signedRequest')->andReturnUsing(function () use (&$seconds, &$answers) {
                $seconds[] = time();

                return array_shift($answers);
            });
        });
        $connection = new SiteConnection(['status' => 'connected', 'wp_url' => 'https://shop.ir', 'plugin_version' => '1.1.0']);
        $connection->id = 7;
        $service = new SiteSeoService($publisher);

        $this->assertSame('الف', $service->meta($connection, 'https://shop.ir/a')['meta_title'], 'خواندن ردشده دوباره امتحان می‌شود');
        $this->assertSame('ب', $service->meta($connection, 'https://shop.ir/b')['meta_title']);
        $this->assertSame(count($seconds), count(array_unique($seconds)), 'هر درخواست در ثانیه‌ی خودش');

        $this->expectException(SeoFixSkippedException::class);
        $service->meta($connection, 'https://shop.ir/author/admin');
    }

    public function test_paginated_archive_pages_are_not_separate_meta_problems(): void
    {
        $this->assertTrue(PageAnalyzer::isPaginated('https://shop.ir/category/x/page/2/'));
        $this->assertTrue(PageAnalyzer::isPaginated('https://shop.ir/shop?paged=3'));
        $this->assertFalse(PageAnalyzer::isPaginated('https://shop.ir/page/about'));
        $this->assertFalse(PageAnalyzer::isPaginated('https://shop.ir/shop?page=1'));
        $this->assertTrue(PageAnalyzer::isPaginated('https://tamiriran.com/%d9%85%d8%a7%d8%b4%db%8c%d9%86-%d8%b8%d8%b1%d9%81%d8%b4%d9%88%db%8c%db%8c/3/'));
        $this->assertFalse(PageAnalyzer::isPaginated('https://blog.ir/2024/05/'));
        $this->assertFalse(PageAnalyzer::isPaginated('https://blog.ir/archives/12'));
        $this->assertFalse(PageAnalyzer::isPaginated('https://shop.ir/product/iphone-15/'));

        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        SiteConnection::forceCreate(['site_id' => $site->id, 'status' => 'connected', 'wp_url' => 'https://shop.ir', 'plugin_version' => '1.1.0']);
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://shop.ir/', 'max_pages' => 10]);
        $page = $audit->pages()->create(['url' => 'https://shop.ir/blog/page/2/', 'url_hash' => sha1('p'), 'status_code' => 200]);
        $issue = $audit->issues()->create(['seo_audit_page_id' => $page->id, 'code' => 'title_duplicate', 'category' => 'content', 'severity' => 'warning']);

        $availability = app(SeoAuditFixService::class)->availability($issue, $site);
        $this->assertFalse($availability['fixable']);
        $this->assertStringContainsString('page 2 or later', (string) $availability['reason']);
    }

    protected function tearDown(): void
    {
        PublicUrl::resolveUsing(null);
        parent::tearDown();
    }

    public function test_scanner_never_requests_internal_addresses(): void
    {
        $this->assertFalse(PublicUrl::isSafe('http://127.0.0.1/'));
        $this->assertFalse(PublicUrl::isSafe('http://localhost:8080/admin'));
        $this->assertFalse(PublicUrl::isSafe('http://169.254.169.254/latest/meta-data/'));
        $this->assertFalse(PublicUrl::isSafe('http://[::1]/'));
        $this->assertFalse(PublicUrl::isSafe('https://mixed.shop.ir/'), 'یک رکورد داخلی کافی است');
        $this->assertFalse(PublicUrl::isSafe('file:///etc/passwd'));
        $this->assertTrue(PublicUrl::isSafe('https://shop.ir/a'));
        $this->assertSame([CURLOPT_RESOLVE => ['shop.ir:443:93.184.216.34']], PublicUrl::pin('https://shop.ir/a'), 'IP بررسی‌شده قفل می‌شود');

        Http::fake([
            'https://shop.ir/old' => Http::response('', 301, ['Location' => 'http://internal.shop.ir/secret']),
            '*' => Http::response('x', 200, ['Content-Type' => 'text/html']),
        ]);
        $service = app(SeoAuditService::class);

        // ریدایرکت به شبکه‌ی داخلی دنبال نمی‌شود
        $this->assertSame(SeoAuditService::BLOCKED, $service->fetch('https://shop.ir/old')['error'] ?? null);

        // سایتی که به خود سرور اشاره می‌کند اصلاً اسکن نمی‌شود
        Bus::fake();
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'localhost', 'url' => 'http://localhost']);
        $audit = $service->start($site);
        $service->step($audit);
        $this->assertSame(SeoAudit::STATUS_FAILED, $audit->refresh()->status);
        $this->assertStringContainsString('private network', (string) $audit->error);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'internal.shop.ir') || str_contains($request->url(), 'localhost'));
    }

    public function test_guide_already_written_for_the_same_page_is_not_charged_again_after_a_rescan(): void
    {
        Bus::fake();
        $site = Site::create(['user_id' => User::factory()->create()->id, 'domain' => 'monolisa.ir', 'url' => 'https://monolisa.ir']);
        $scan = function () use ($site) {
            $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://monolisa.ir/', 'max_pages' => 20, 'site_checks' => []]);
            $page = $audit->pages()->create(['url' => 'https://monolisa.ir/product/1/x/', 'url_hash' => sha1('x'.$audit->id), 'status_code' => 200, 'data' => []]);

            return $audit->issues()->create(['seo_audit_page_id' => $page->id, 'code' => 'thin_content', 'category' => 'content', 'severity' => 'warning']);
        };
        $old = $scan();
        $advice = ['status' => 'ready', 'summary' => 'متن را کامل کنید', 'impact' => 'medium', 'steps' => ['یک'], 'code' => '', 'code_language' => ''];
        $old->update(['advice' => $advice]);
        $new = $scan();

        app(SeoAuditFixService::class)->startAdvice($new->load('page'), $site);

        $this->assertSame($advice, $new->refresh()->advice);
        Bus::assertNotDispatched(\App\Jobs\SeoAuditFixJob::class);

        // جواب‌های اسکن‌های موجود یک بار به حافظه‌ی دائمی منتقل می‌شوند (اسکن‌های قدیمی بعداً پاک می‌شوند)
        $old->update(['fix' => ['type' => 'meta_description', 'proposal' => ['value' => 'توضیح قبلی']]]);
        \App\Models\SeoAiAnswer::query()->delete();
        $this->artisan('seo-audit:remember-answers')->assertSuccessful();
        $this->assertSame($advice, \App\Models\SeoAiAnswer::recall($site->id, SeoAuditFixService::adviceKey($new)));
    }

    public function test_refund_command_returns_credit_only_for_fixes_that_never_reached_the_site_and_only_once(): void
    {
        Schema::create('subscriptions', function ($t) {
            $t->id();
            $t->foreignId('user_id');
            $t->decimal('credit_used', 12, 4)->default(0);
            $t->unsignedBigInteger('tokens_used')->default(0);
            $t->timestamps();
        });
        Schema::create('token_usage_records', function ($t) {
            $t->id();
            $t->foreignId('user_id');
            $t->foreignId('subscription_id')->nullable();
            $t->string('service_name');
            $t->decimal('credit', 12, 4)->default(0);
            $t->unsignedInteger('total_tokens')->default(0);
            $t->json('metadata')->nullable();
            $t->timestamps();
        });
        $site = Site::create(['user_id' => User::factory()->create()->id, 'domain' => 'nbky.ir', 'url' => 'https://nbky.ir']);
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://nbky.ir/', 'max_pages' => 20, 'site_checks' => []]);
        $applied = $audit->issues()->create(['code' => 'title_long', 'category' => 'content', 'severity' => 'warning', 'fix_status' => 'applied']);
        $failed = $audit->issues()->create(['code' => 'img_alt_missing', 'category' => 'images', 'severity' => 'warning', 'fix_status' => 'failed']);
        $subId = DB::table('subscriptions')->insertGetId(['user_id' => $site->user_id, 'credit_used' => 100, 'tokens_used' => 5000]);
        $usage = fn (string $service, float $credit, int $issue, array $extra = []) => DB::table('token_usage_records')->insert([
            'user_id' => $site->user_id, 'subscription_id' => $subId, 'service_name' => $service, 'credit' => $credit, 'total_tokens' => 1000,
            'metadata' => json_encode(['seo_audit_issue_id' => $issue] + $extra), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $usage('ai.seo_audit_meta_title', 2, $applied->id);         // روی سایت نشست: حساب می‌ماند
        $usage('ai.seo_audit_image_alts', 3, $failed->id);          // اعمال نشد: برمی‌گردد
        $usage('ai.seo_audit_meta_description', 4, 999999);        // ایرادش با اسکن قدیمی پاک شده: برمی‌گردد
        $usage('ai.seo_audit_image_alts', 5, $failed->id, ['refunded_at' => 'x']); // قبلاً برگشته
        $used = fn () => (float) DB::table('subscriptions')->where('id', $subId)->value('credit_used');

        $this->artisan('seo-audit:refund', ['domain' => 'nbky.ir'])->assertSuccessful();
        $this->assertSame(100.0, $used(), 'بدون --apply فقط گزارش');

        $this->artisan('seo-audit:refund', ['domain' => 'nbky.ir', '--apply' => true])->assertSuccessful();
        $this->assertSame(93.0, $used());
        $this->assertSame(3000, (int) DB::table('subscriptions')->where('id', $subId)->value('tokens_used'));

        $this->artisan('seo-audit:refund', ['domain' => 'nbky.ir', '--apply' => true])->assertSuccessful();
        $this->assertSame(93.0, $used(), 'دوبار برنمی‌گردد');
    }

    public function test_user_types_how_many_pages_to_scan_within_their_limit(): void
    {
        Bus::fake();
        Http::fake(['*' => Http::response('', 404)]);
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'big.ir', 'url' => 'https://big.ir']);
        $paid = false;
        $this->mock(SubscriptionService::class, function ($mock) use (&$paid) {
            $mock->shouldReceive('hasActivePaidPlan')->andReturnUsing(function () use (&$paid) {
                return $paid;
            });
        });
        $this->actingAs($user, 'sanctum');
        $start = fn (int $pages) => $this->postJson("/api/v1/sites/{$site->token}/seo-audit", ['pages' => $pages]);
        $last = fn () => SeoAudit::where('site_id', $site->id)->latest('id')->value('max_pages');

        // رایگان: عدد دلخواه تا ۵۰؛ بیشتر اشتراک می‌خواهد
        $start(37)->assertStatus(202);
        $this->assertSame(37, $last());
        SeoAudit::query()->update(['status' => SeoAudit::STATUS_DONE]);
        $start(120)->assertStatus(402)->assertJsonPath('code', 'needs_plan');

        // با اشتراک: تا سقف (۲۰۰۰)؛ کمتر از ۱۰ یا بیشتر از سقف پذیرفته نمی‌شود
        $paid = true;
        $start(1234)->assertStatus(202);
        $this->assertSame(1234, $last());
        SeoAudit::query()->update(['status' => SeoAudit::STATUS_DONE]);
        $start(2001)->assertStatus(422);
        $start(5)->assertStatus(422);

        // اسکن بزرگ وقت بیشتری برای خزش دارد، ولی نه بی‌نهایت
        $this->assertSame(15, SeoAuditService::crawlMinutes(500));
        $this->assertSame(34, SeoAuditService::crawlMinutes(2000));
        $this->assertSame(45, SeoAuditService::crawlMinutes(6000));
    }

    public function test_agent_that_applied_nothing_still_finishes(): void
    {
        Http::fake(['*' => Http::response('<html></html>')]);
        $site = Site::create(['user_id' => User::factory()->create()->id, 'domain' => 'monolisa.ir', 'url' => 'https://monolisa.ir']);
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://monolisa.ir/', 'max_pages' => 20, 'site_checks' => []]);

        // همه‌ی موارد رد شدند (۰ تغییر): قبلاً «Call to a member function getKey() on string» می‌داد
        $warm = new \ReflectionMethod(SeoAutoFixService::class, 'warmCache');
        $warm->invoke(app(SeoAutoFixService::class), $audit, []);
        Http::assertSent(fn ($r) => $r->url() === 'https://monolisa.ir/');
    }

    public function test_stuck_scan_and_agent_are_recovered(): void
    {
        Bus::fake();
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        $stuck = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_CRAWLING, 'start_url' => 'https://shop.ir/', 'max_pages' => 10]);
        SeoAudit::whereKey($stuck->id)->update(['updated_at' => now()->subMinutes(45)]);
        $service = app(SeoAuditService::class);

        $this->assertSame(SeoAudit::STATUS_FAILED, $service->latest($site)->status, 'اسکن گیرکرده شکست‌خورده نشان داده می‌شود');

        $fresh = $service->start($site);
        $this->assertNotSame($stuck->id, $fresh->id);
        $this->assertSame($fresh->id, $service->start($site)->id, 'اسکنی که کار می‌کند تکراری شروع نمی‌شود');

        $done = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://shop.ir/', 'max_pages' => 10,
            'autofix' => ['status' => 'running', 'applied_ids' => [1], 'steps' => [], 'log' => [], 'done' => 1, 'failed' => 0, 'total' => 2]]);
        SeoAudit::whereKey($done->id)->update(['updated_at' => now()->subMinutes(45)]);
        $state = SeoAutoFixService::present($done->refresh());
        $this->assertSame('failed', $state['status']);
        $this->assertTrue($state['can_revert']);
    }

    public function test_fix_job_never_leaves_an_issue_spinning(): void
    {
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://shop.ir/', 'max_pages' => 10]);
        $issue = $audit->issues()->create(['code' => 'title_missing', 'category' => 'content', 'severity' => 'error', 'fix_status' => 'generating', 'advice' => ['status' => 'generating']]);

        $job = new SeoAuditFixJob($issue->id, 'generate');
        $this->assertGreaterThan(1, $job->tries, 'انتظار برای قفل نباید Job را شکست بدهد');
        $this->assertSame(1, $job->maxExceptions);

        $job->failed(new \RuntimeException('timeout'));
        $this->assertSame('failed', $issue->refresh()->fix_status);

        $issue->update(['fix_status' => 'applying']);
        (new SeoAuditFixJob($issue->id, 'apply'))->failed(null);
        $this->assertSame('ready', $issue->refresh()->fix_status);

        (new SeoAuditFixJob($issue->id, 'advise'))->failed(null);
        $this->assertSame('failed', $issue->refresh()->advice['status']);
    }

    public function test_site_identity_credit_comes_from_the_same_source_everywhere(): void
    {
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        $this->mock(SubscriptionService::class, fn ($mock) => $mock->shouldReceive('hasActivePaidPlan')->andReturn(false));
        $agent = app(SeoAutoFixService::class);

        $this->assertGreaterThan(0, $agent->creditPerFix('site_identity', $site), 'نام و شعار سایت با هوش مصنوعی ساخته می‌شود');
        $this->assertGreaterThan(0, $agent->creditPerFix('advice', $site));
        $this->assertSame(0.0, $agent->creditPerFix('h1_demote', $site));
    }

    public function test_user_picks_scan_size_and_full_scan_needs_a_plan(): void
    {
        Bus::fake();
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        $paid = false;
        $this->mock(SubscriptionService::class, function ($mock) use (&$paid) {
            $mock->shouldReceive('hasActivePaidPlan')->andReturnUsing(function () use (&$paid) {
                return $paid;
            });
            $mock->shouldReceive('hasAvailableCredit')->andReturn(false);
        });
        $this->actingAs($user, 'sanctum');
        $url = "/api/v1/sites/{$site->token}/seo-audit";

        $this->postJson($url, ['pages' => 500])->assertStatus(402)->assertJsonPath('code', 'needs_plan');
        $this->postJson($url, ['pages' => 5])->assertStatus(422); // کمتر از کمترین؛ عدد دلخواه بین ۱۰ و سقف پذیرفته است
        $this->postJson($url)->assertStatus(202)->assertJsonPath('data.max_pages', 20);

        SeoAudit::query()->update(['status' => SeoAudit::STATUS_DONE]);
        $this->postJson($url, ['pages' => 50])->assertStatus(202)->assertJsonPath('data.max_pages', 50);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.scan.sizes.0', ['pages' => 20, 'allowed' => true])
            ->assertJsonPath('data.scan.sizes.2', ['pages' => 500, 'allowed' => false]);

        $paid = true;
        SeoAudit::query()->update(['status' => SeoAudit::STATUS_DONE]);
        $this->postJson($url, ['pages' => 500])->assertStatus(202)->assertJsonPath('data.max_pages', 500);

        // ۶ اسکن در ساعت؛ بعدی پیام فارسی با زمان انتظار می‌گیرد
        $this->postJson($url, ['pages' => 5])->assertStatus(422);
        $this->postJson($url)->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'دقیقه'));
    }

    public function test_crawl_is_parallel_and_stops_early_when_the_site_stops_answering(): void
    {
        config(['seobot.audit.delay_ms' => 0, 'seobot.audit.fail_streak_stop' => 4, 'seobot.crawler.relay.enabled' => false]);
        $links = implode('', array_map(fn ($i) => "<a href=\"/p{$i}\">{$i}</a>", range(1, 30)));
        $html = ['Content-Type' => 'text/html; charset=utf-8'];
        Http::fake([
            'https://shop.ir/robots.txt' => Http::response('', 404),
            'https://shop.ir/sitemap*' => Http::response('', 404),
            'https://shop.ir/wp-sitemap.xml' => Http::response('', 404),
            'http://shop.ir/' => Http::response('', 301, ['Location' => 'https://shop.ir/']),
            'https://www.shop.ir/' => Http::response('', 301, ['Location' => 'https://shop.ir/']),
            'https://shop.ir/sevof-check-*' => Http::response('nf', 404, $html),
            'https://shop.ir/' => Http::response("<html lang=\"fa\"><head><title>فروشگاه</title></head><body><h1>فروشگاه</h1>{$links}</body></html>", 200, $html),
            'https://shop.ir/p*' => Http::failedConnection('Operation timed out after 12000 milliseconds'),
            '*' => Http::response('', 404),
        ]);

        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        Bus::fake();
        $service = app(SeoAuditService::class);
        $audit = $service->start($site, 500);

        for ($i = 0; $i < 10 && $service->step($audit->refresh()); $i++);

        $audit->refresh();
        $this->assertSame(SeoAudit::STATUS_DONE, $audit->status, (string) $audit->error);
        $this->assertSame('unresponsive', $audit->summary['crawl_stopped']);
        $this->assertLessThan(12, $audit->summary['pages'], 'بعد از چند صفحه‌ی بی‌پاسخ متوقف شد، نه بعد از هر ۳۰ صفحه');
        $this->assertSame(0, $audit->summary['broken_pages'], 'صفحه‌ی بی‌پاسخ «خراب» شمرده نمی‌شود');
        $this->assertGreaterThanOrEqual(4, $audit->summary['unreachable_pages']);
        $this->assertTrue($audit->issues()->where('code', 'site_slow_server')->exists());
        $this->assertFalse($audit->site_checks['sitemap_found']);
        $this->assertTrue($audit->issues()->where('code', 'site_sitemap_missing')->exists(), 'سایت‌مپی که ۴۰۴ می‌دهد واقعاً نیست');
    }

    public function test_slow_sitemap_is_unknown_not_missing_and_bom_sitemap_is_read(): void
    {
        config(['seobot.audit.delay_ms' => 0, 'seobot.crawler.relay.enabled' => false]);
        $html = ['Content-Type' => 'text/html; charset=utf-8'];
        $page = '<html lang="fa"><head><title>فروشگاه آنلاین لوازم خانگی</title></head><body><h1>فروشگاه</h1></body></html>';
        $site = Site::create(['user_id' => User::factory()->create()->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        Bus::fake();
        $service = app(SeoAuditService::class);

        // Rank Math: سایت‌مپ پویاست و از سرور خارج از ایران به مهلت نمی‌رسد
        Http::fake([
            'https://shop.ir/robots.txt' => Http::response("User-agent: *\nSitemap: https://shop.ir/sitemap_index.xml", 200, ['Content-Type' => 'text/plain']),
            'https://shop.ir/sitemap_index.xml' => Http::failedConnection('cURL error 28: Operation timed out after 12001 milliseconds'),
            'https://bom.ir/robots.txt' => Http::response("User-agent: *\nSitemap: https://bom.ir/sitemap_index.xml", 200, ['Content-Type' => 'text/plain']),
            'https://bom.ir/sitemap_index.xml' => Http::response("\xEF\xBB\xBF\n".'<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://bom.ir/page-sitemap.xml</loc></sitemap></sitemapindex>', 200, ['Content-Type' => 'text/xml']),
            'https://bom.ir/page-sitemap.xml' => Http::response('<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://bom.ir/</loc></url><url><loc>https://bom.ir/about</loc></url></urlset>', 200, ['Content-Type' => 'text/xml']),
            'https://bom.ir/*' => Http::response($page, 200, $html),
            'https://shop.ir/*' => Http::response($page, 200, $html),
            '*' => Http::response('', 404),
        ]);
        $audit = $service->start($site, 20);
        for ($i = 0; $i < 10 && $service->step($audit->refresh()); $i++);
        $audit->refresh();

        $this->assertSame(SeoAudit::STATUS_DONE, $audit->status, (string) $audit->error);
        $this->assertNull($audit->site_checks['sitemap_found'], 'جواب نداد یعنی نامعلوم، نه «ندارد»');
        $this->assertStringContainsString('timed out', $audit->site_checks['sitemap_error']);
        $this->assertFalse($audit->issues()->where('code', 'site_sitemap_missing')->exists());

        // BOM پیش از <?xml
        $site = Site::create(['user_id' => $site->user_id, 'domain' => 'bom.ir', 'url' => 'https://bom.ir']);
        $audit = $service->start($site, 20);
        for ($i = 0; $i < 10 && $service->step($audit->refresh()); $i++);
        $audit->refresh();

        $this->assertTrue($audit->site_checks['sitemap_found']);
        $this->assertSame(2, $audit->site_checks['sitemap_urls']);
        $this->assertFalse($audit->issues()->where('code', 'site_sitemap_missing')->exists());
    }

    public function test_crawl_respects_the_total_time_cap(): void
    {
        config(['seobot.audit.delay_ms' => 0, 'seobot.audit.max_crawl_minutes' => 0, 'seobot.crawler.relay.enabled' => false]);
        Http::fake(['*' => Http::response('<html><head><title>فروشگاه آنلاین لوازم</title></head><body><h1>x</h1><a href="/a">a</a></body></html>', 200, ['Content-Type' => 'text/html'])]);
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        Bus::fake();
        $service = app(SeoAuditService::class);
        $audit = $service->start($site, 50);

        for ($i = 0; $i < 10 && $service->step($audit->refresh()); $i++);

        $this->assertSame('time_limit', $audit->refresh()->summary['crawl_stopped']);
        $this->assertSame(SeoAudit::STATUS_DONE, $audit->status);
    }

    public function test_scan_started_before_the_update_finishes_with_what_it_has(): void
    {
        // اسکنی که با نسخه‌ی قبل شروع شده: crawl_started_at ندارد و ساعت‌ها در حال خزش است
        config(['seobot.audit.delay_ms' => 0]);
        Http::fake(['*' => Http::response('<html><head><title>فروشگاه آنلاین لوازم</title></head><body><h1>x</h1></body></html>', 200, ['Content-Type' => 'text/html'])]);
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_CRAWLING, 'start_url' => 'https://shop.ir/', 'max_pages' => 500,
            'started_at' => now()->subMinutes(170), 'pages_crawled' => 1, 'site_checks' => ['origin' => 'https://shop.ir', 'via' => 'direct']]);
        $homeData = (new PageAnalyzer)->analyze('https://shop.ir/', '<html><head><title>فروشگاه آنلاین لوازم</title></head><body><h1>x</h1><a href="/a">a</a></body></html>');
        $audit->pages()->create(['url' => 'https://shop.ir/', 'url_hash' => sha1('https://shop.ir/'), 'depth' => 0, 'status_code' => 200, 'fetched_at' => now(), 'data' => $homeData]);
        $audit->pages()->create(['url' => 'https://shop.ir/a', 'url_hash' => sha1('https://shop.ir/a'), 'depth' => 1]);
        $service = app(SeoAuditService::class);

        for ($i = 0; $i < 5 && $service->step($audit->refresh()); $i++);

        $audit->refresh();
        $this->assertSame(SeoAudit::STATUS_DONE, $audit->status, 'از اول شروع نمی‌شود؛ با همان صفحه‌ها تمام می‌شود');
        $this->assertSame('time_limit', $audit->summary['crawl_stopped']);
        $this->assertSame(1, $audit->pages_crawled);
    }

    public function test_user_can_stop_a_scan_and_see_results_so_far(): void
    {
        config(['seobot.audit.delay_ms' => 0]);
        Http::fake(['*' => Http::response('<html><head><title>فروشگاه آنلاین لوازم</title></head><body><h1>x</h1></body></html>', 200, ['Content-Type' => 'text/html'])]);
        Bus::fake();
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_CRAWLING, 'start_url' => 'https://shop.ir/', 'max_pages' => 500,
            'started_at' => now(), 'pages_crawled' => 1, 'site_checks' => ['origin' => 'https://shop.ir', 'via' => 'direct', 'crawl_started_at' => now()->timestamp]]);
        $homeData = (new PageAnalyzer)->analyze('https://shop.ir/', '<html><head><title>فروشگاه آنلاین لوازم</title></head><body><h1>x</h1><a href="/a">a</a></body></html>');
        $audit->pages()->create(['url' => 'https://shop.ir/', 'url_hash' => sha1('h'), 'depth' => 0, 'status_code' => 200, 'fetched_at' => now(), 'data' => $homeData]);
        $audit->pages()->create(['url' => 'https://shop.ir/a', 'url_hash' => sha1('a'), 'depth' => 1]);

        $this->actingAs($user, 'sanctum')->postJson("/api/v1/sites/{$site->token}/seo-audit/stop")->assertOk()->assertJsonPath('data.status', 'analyzing');

        // Job خزشی که هنوز در حال کار بود، کنار می‌کشد و صفحه‌ی دیگری نمی‌خواند
        $service = app(SeoAuditService::class);
        for ($i = 0; $i < 5 && $service->step($audit->refresh()); $i++);

        $audit->refresh();
        $this->assertSame(SeoAudit::STATUS_DONE, $audit->status, (string) $audit->error);
        $this->assertSame('user', $audit->summary['crawl_stopped']);
        $this->assertSame(1, $audit->pages_crawled);
        $this->assertNull($audit->pages()->where('url', 'https://shop.ir/a')->value('fetched_at'));

        // اسکنی که هنوز صفحه‌ای نخوانده لغو می‌شود
        $queued = $service->start($site, 20);
        $this->postJson("/api/v1/sites/{$site->token}/seo-audit/stop")->assertOk()->assertJsonPath('data.status', 'failed');
        $this->postJson("/api/v1/sites/{$site->token}/seo-audit/stop")->assertStatus(409);
        $this->assertSame('You cancelled the scan.', $queued->refresh()->error);
    }

    /** اسکن با ایرادهای پایه، توضیحات، OG/canonical و alt؛ برای تست‌های برنامه‌ی درمان. */
    protected function treatmentAudit(?string $seoPlugin = null, ?string $pluginVersion = '1.1.0'): array
    {
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        if ($pluginVersion) {
            SiteConnection::forceCreate(['site_id' => $site->id, 'status' => 'connected', 'wp_url' => 'https://shop.ir', 'plugin_version' => $pluginVersion]);
        }
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://shop.ir/', 'max_pages' => 20,
            'site_checks' => ['wp' => ['seo_plugin' => $seoPlugin]]]);
        $audit->issues()->create(['code' => 'site_search_hidden', 'category' => 'technical', 'severity' => 'error']);
        foreach (range(1, 5) as $i) {
            $page = $audit->pages()->create(['url' => "https://shop.ir/p{$i}", 'url_hash' => sha1("p{$i}"), 'status_code' => 200, 'data' => ['title' => "صفحه {$i}", 'excerpt' => 'باتری']]);
            $audit->issues()->create(['seo_audit_page_id' => $page->id, 'code' => 'meta_desc_missing', 'category' => 'content', 'severity' => 'warning']);
            $audit->issues()->create(['seo_audit_page_id' => $page->id, 'code' => 'og_missing', 'category' => 'content', 'severity' => 'notice']);
            $audit->issues()->create(['seo_audit_page_id' => $page->id, 'code' => 'img_alt_missing', 'category' => 'images', 'severity' => 'warning',
                'details' => ['images' => ["https://shop.ir/wp-content/uploads/b{$i}-300x200.jpg"], 'count' => 1]]);
        }

        return [$site, $audit];
    }

    public function test_free_credit_fixes_the_most_important_first_and_says_so(): void
    {
        [$site, $audit] = $this->treatmentAudit();
        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('hasActivePaidPlan')->andReturn(false);
            $mock->shouldReceive('hasAvailableCredit')->andReturn(true);
            $mock->shouldReceive('getActiveSubscription')->andReturn(\Mockery::mock(Subscription::class)->shouldReceive('remainingCredit')->andReturn(0.5)->getMock());
        });
        $agent = app(SeoAutoFixService::class);
        $perMeta = $agent->creditPerFix('meta_description', $site);
        $this->assertGreaterThan(0, $perMeta);

        $plan = $agent->plan($audit);

        // credit units are cents ($0.01); 0.5 credit fits only a couple of AI fixes
        $this->assertSame(12, $plan['potential']);
        $this->assertSame(12, $plan['total_possible']);
        $this->assertTrue($plan['limited'], '0.5 credit cannot fix everything');
        $this->assertLessThanOrEqual(0.5, $plan['credit']);
        // رفع‌های بدون هوش مصنوعی (دیده شدن، سئوی پایه) همیشه، بعد مهم‌ترین‌ها تا سقف کریدیت
        $this->assertSame(['site_visibility', 'seo_essentials'], array_slice(array_column($plan['steps'], 'type'), 0, 2));
        $this->assertSame(2 + (int) floor(0.5 / $perMeta), $plan['total']);
    }

    public function test_before_connecting_the_user_sees_what_sevof_would_fix(): void
    {
        [$site, $audit] = $this->treatmentAudit('yoast', null);
        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('hasActivePaidPlan')->andReturn(false);
            $mock->shouldReceive('getActiveSubscription')->andReturn(null);
        });

        $plan = app(SeoAutoFixService::class)->plan($audit);

        $this->assertSame(0, $plan['total'], 'سایت وصل نیست؛ همین الان چیزی اجرا نمی‌شود');
        // با Yoast، OG را خود Yoast می‌سازد و جزو کار یوتیکس نیست: دیده شدن + ۵ توضیح + ۵ alt
        $this->assertSame(11, $plan['potential']);
        $this->assertNotContains('seo_essentials', array_column($plan['potential_steps'], 'type'));
    }

    public function test_image_alts_outside_posts_are_fixed_in_the_media_library_and_revert(): void
    {
        Bus::fake();
        [$site, $audit] = $this->treatmentAudit();
        $issue = $audit->issues()->where('code', 'img_alt_missing')->first();
        $calls = [];
        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('hasActivePaidPlan')->andReturn(false);
            $mock->shouldReceive('hasAvailableCredit')->andReturn(true);
        });
        $this->mock(SiteSeoService::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('connection')->andReturnUsing(fn ($site) => $site->connection);
            $mock->shouldReceive('supportsMedia')->andReturn(true);
            $mock->shouldReceive('outdated')->andReturn(false);
            $mock->shouldReceive('putImageAlts')->andReturnUsing(function ($c, $alts, $force = false) use (&$calls) {
                $calls[] = [$alts, $force];

                return ['results' => array_map(fn ($a) => ['url' => $a['url'], 'id' => 7, 'previous' => '', 'applied' => true], $alts)];
            });
        });
        $this->mock(ArticleWriterService::class, fn ($mock) => $mock->shouldReceive('chat')->andReturn(['alts' => [['index' => 0, 'alt' => 'باتری اتمی ۶۰ آمپر']]]));
        $fixes = app(SeoAuditFixService::class);

        $this->assertSame('site_media', $fixes->availability($issue->load('page'), $site)['via']);
        $fixes->queue($site, [$issue]);
        $fixes->generate($issue->refresh());
        $fixes->apply($issue->refresh());

        $this->assertSame('applied', $issue->refresh()->fix_status);
        // اول پرسش بی‌اثر (alt خالی، بدون force) که کدام تصویر در رسانه است و alt ندارد؛ بعد خود alt
        $this->assertSame([[['url' => 'https://shop.ir/wp-content/uploads/b1-300x200.jpg', 'alt' => '']], false], $calls[0]);
        $this->assertSame([[['url' => 'https://shop.ir/wp-content/uploads/b1-300x200.jpg', 'alt' => 'باتری اتمی ۶۰ آمپر']], false], $calls[1]);

        $fixes->revert($issue);
        $this->assertSame('reverted', $issue->refresh()->fix_status);
        $this->assertSame([[['url' => 'https://shop.ir/wp-content/uploads/b1-300x200.jpg', 'alt' => '']], true], $calls[2], 'برگرداندن با force، alt قبلی (خالی) را برمی‌گرداند');
    }

    public function test_broken_plugin_key_stops_the_alt_fix_before_any_credit_is_used(): void
    {
        Bus::fake();
        [$site, $audit] = $this->treatmentAudit();
        $issue = $audit->issues()->where('code', 'img_alt_missing')->first();
        $this->mock(SubscriptionService::class, fn ($mock) => $mock->shouldReceive('hasAvailableCredit')->andReturn(true));
        $this->mock(SiteSeoService::class, function ($mock) {
            $mock->shouldReceive('connection')->andReturnUsing(fn ($site) => $site->connection);
            $mock->shouldReceive('supportsMedia')->andReturn(true);
            $mock->shouldReceive('outdated')->andReturn(false);
            $mock->shouldReceive('putImageAlts')->andThrow(new \RuntimeException('کلید اتصال افزونه‌ی یوتیکس روی سایت با پنل یکی نیست'));
        });
        $this->mock(ArticleWriterService::class, fn ($mock) => $mock->shouldReceive('chat')->never());
        $fixes = app(SeoAuditFixService::class);
        $fixes->queue($site, [$issue->load('page')]);

        $this->expectExceptionMessage('کلید اتصال');
        $fixes->generate($issue->refresh());
    }

    public function test_user_fixes_only_the_problems_they_ticked(): void
    {
        Bus::fake();
        [$site, $audit] = $this->treatmentAudit();
        $user = $site->user;
        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('hasActivePaidPlan')->andReturn(false);
            $mock->shouldReceive('hasAvailableCredit')->andReturn(true);
            $mock->shouldReceive('getActiveSubscription')->andReturn(\Mockery::mock(Subscription::class)->shouldReceive('remainingCredit')->andReturn(100.0)->getMock());
        });
        $this->mock(SiteSeoService::class, function ($mock) {
            $mock->shouldReceive('connection')->andReturnUsing(fn ($site) => $site->connection);
            $mock->shouldReceive('supportsMedia')->andReturn(true);
            $mock->shouldReceive('outdated')->andReturn(false);
        });
        $this->actingAs($user, 'sanctum');

        // گروه تصویر: تعداد خود تصویرها، و همه قابل رفع (از کتابخانه‌ی رسانه)
        $groups = collect($this->getJson("/api/v1/sites/{$site->token}/seo-audit")->assertOk()->json('data.groups'))->keyBy('code');
        $this->assertSame(5, $groups['img_alt_missing']['images']);
        $this->assertSame(5, $groups['img_alt_missing']['fixable']);
        $this->assertNull($groups['meta_desc_missing']['images']);

        $this->postJson("/api/v1/sites/{$site->token}/seo-audit/autofix", ['codes' => ['meta_desc_missing']])->assertStatus(202);

        $state = $audit->refresh()->autofix;
        $this->assertSame(5, $state['total'], 'فقط ۵ توضیح متا، نه دیده شدن یا alt');
        $this->assertSame(['meta_description'], array_column($state['steps'], 'type'));
    }

    public function test_a_change_already_made_is_never_redone_or_charged_again_and_the_agent_can_stop(): void
    {
        Bus::fake();
        [$site, $audit] = $this->treatmentAudit();
        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('hasActivePaidPlan')->andReturn(false);
            $mock->shouldReceive('hasAvailableCredit')->andReturn(true);
            $mock->shouldReceive('getActiveSubscription')->andReturn(\Mockery::mock(Subscription::class)->shouldReceive('remainingCredit')->andReturn(100.0)->getMock());
        });
        $this->mock(SiteSeoService::class, function ($mock) {
            $mock->shouldReceive('connection')->andReturnUsing(fn ($site) => $site->connection);
            $mock->shouldReceive('supportsMedia')->andReturn(true);
            $mock->shouldReceive('outdated')->andReturn(false);
            // تصویر در رسانه از قبل alt دارد ولی المنتور آن را چاپ نمی‌کند: افزونه چیزی عوض نمی‌کند
            $mock->shouldReceive('putImageAlts')->andReturnUsing(fn ($c, $alts) => ['results' => array_map(fn ($a) => ['url' => $a['url'], 'id' => 7, 'previous' => 'لوگو', 'applied' => false], $alts)]);
        });
        // alt تصویری که در رسانه alt دارد اصلاً به هوش مصنوعی نمی‌رسد (کریدیت خرج نمی‌شود)
        $this->mock(ArticleWriterService::class, fn ($mock) => $mock->shouldReceive('chat')->never());
        $fixes = app(SeoAuditFixService::class);
        $agent = app(SeoAutoFixService::class);
        $issueOn = fn (SeoAudit $a, string $code, string $path) => $a->issues()->where('code', $code)->whereHas('page', fn ($q) => $q->where('url', "https://shop.ir/{$path}"))->first();

        // اجرای قبلی: توضیح p1 اعمال شد؛ alt تصویر p2 اثری روی سایت نداشت
        $issueOn($audit, 'meta_desc_missing', 'p1')->update(['fix_status' => SeoAuditIssue::FIX_APPLIED]);
        $alt = $issueOn($audit, 'img_alt_missing', 'p2');
        $fixes->queue($site, [$alt]);
        try {
            $fixes->generate($alt->refresh());
            $fixes->apply($alt->refresh());
            $this->fail('alt بی‌اثر نباید «اعمال شد» حساب شود');
        } catch (SeoFixSkippedException $e) {
            $alt->update(['fix_status' => SeoAuditIssue::FIX_FAILED, 'fix_error' => $e->getMessage()]);
        }
        $this->assertTrue($alt->refresh()->fix['no_effect']);

        // اسکن بعدی (کش LiteSpeed هنوز نسخه‌ی قدیمی را نشان می‌دهد): همان ایرادها دوباره پیدا می‌شوند
        $next = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://shop.ir/', 'max_pages' => 20, 'site_checks' => ['wp' => ['seo_plugin' => null]]]);
        foreach (['p1' => 'meta_desc_missing', 'p2' => 'img_alt_missing', 'p3' => 'meta_desc_missing'] as $path => $code) {
            $page = $next->pages()->create(['url' => "https://shop.ir/{$path}", 'url_hash' => sha1("next-{$path}"), 'status_code' => 200, 'data' => ['title' => $path, 'excerpt' => 'باتری']]);
            $next->issues()->create(['seo_audit_page_id' => $page->id, 'code' => $code, 'category' => 'content', 'severity' => 'warning',
                'details' => $code === 'img_alt_missing' ? ['images' => ['https://shop.ir/wp-content/uploads/b2-300x200.jpg'], 'count' => 1] : null]);
        }

        $plan = $agent->plan($next);
        // p1 اعمال شده بود؛ alt بی‌اثر p2 «رفع‌شده» نیست ولی دوباره هم پیشنهاد نمی‌شود (جزو کارهای دستی)
        $this->assertSame(1, $plan['already_fixed']);
        $this->assertSame([$issueOn($next, 'meta_desc_missing', 'p3')->id], $plan['issue_ids'], 'فقط p3 که قبلاً رفع نشده');

        try {
            $agent->start($next, ['img_alt_missing']);
            $this->fail('کاری که قبلاً بی‌اثر بود دوباره شروع نمی‌شود');
        } catch (RuntimeException $e) {
            // alt بی‌اثر «قبلاً رفع شده» نیست؛ پیام درست این است که چیزی برای رفع خودکار نمانده
            $this->assertStringContainsString('No automatically fixable issues are left', $e->getMessage());
        }

        // توقف از فرانت: کار بعدی شروع نمی‌شود
        $agent->start($next, ['meta_desc_missing']);
        $this->actingAs($site->user, 'sanctum');
        $this->postJson("/api/v1/sites/{$site->token}/seo-audit/autofix/stop", ['audit_id' => $next->id])->assertStatus(202);
        $this->assertNull($agent->runBatch($next->refresh()));

        $state = $next->refresh()->autofix;
        $this->assertSame('stopped', $state['status']);
        $this->assertSame(0, $state['done']);
        $this->assertNull($issueOn($next, 'meta_desc_missing', 'p3')->fix_status);
    }

    public function test_titles_never_leave_over_60_characters_because_of_an_appended_brand(): void
    {
        // همان عنوانی که روی nbky.ir فرستاده شد (۶۷ کاراکتر)
        $this->assertSame('شیرآلات پدالی تک کاناله برای روشویی', SeoAuditFixService::fitTitle('شیرآلات پدالی تک کاناله برای روشویی | شرکت دانش بنیان بهینه‌کار یزد', 60));
        $this->assertSame('برنج آلیاژی با آبکاری کروم باکیفیت | بهینه‌کار یزد', SeoAuditFixService::fitTitle('برنج آلیاژی با آبکاری کروم باکیفیت | بهینه‌کار یزد', 60));
        $this->assertSame('لنت ترمز دنا امکو با کیفیت عالی', SeoAuditFixService::fitTitle('لنت ترمز دنا امکو با کیفیت عالی و ایمنی بالا برای خودرو', 32));
    }

    public function test_http_and_https_copies_of_a_page_are_not_duplicates_of_each_other(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $site = Site::create(['user_id' => User::factory()->create()->id, 'domain' => 'nbky.ir', 'url' => 'https://nbky.ir']);
        $audit = SeoAudit::create(['site_id' => $site->id, 'status' => SeoAudit::STATUS_DONE, 'start_url' => 'https://nbky.ir/', 'max_pages' => 20, 'site_checks' => ['origin' => 'https://nbky.ir']]);
        $html = '<html lang="fa"><head><title>درباره بهینه‌کار یزد | نوآوری در صرفه‌جویی آب</title></head><body><h1>درباره</h1><p>متن</p></body></html>';
        $data = app(PageAnalyzer::class)->analyze('https://nbky.ir/about-us/', $html);
        foreach (['https://nbky.ir/about-us/' => [], 'http://nbky.ir/about-us/' => [['url' => 'http://nbky.ir/about-us/', 'status' => 301]]] as $url => $redirects) {
            $audit->pages()->create(['url' => $url, 'url_hash' => sha1($url), 'final_url' => 'https://nbky.ir/about-us/', 'redirects' => $redirects, 'status_code' => 200,
                'content_type' => 'text/html', 'fetched_at' => now(), 'data' => $data]);
        }

        $finalize = new \ReflectionMethod(SeoAuditService::class, 'finalize');
        $finalize->invoke(app(SeoAuditService::class), $audit, ['images' => [], 'external' => []]);

        $codes = $audit->issues()->pluck('code')->all();
        $this->assertNotContains('title_duplicate', $codes);
        $this->assertSame(1, count(array_keys($codes, 'meta_desc_missing')), 'ایراد همان صفحه یک بار شمرده می‌شود');
    }

    public function test_template_images_and_a_too_long_shop_name_become_one_site_issue(): void
    {
        $shop = 'زیپلند - Zipland.ir - فروشگاه تخصصی عطر و ادکلن';
        $home = new SeoAuditPage(['data' => ['title' => $shop]]);
        $badge = 'https://zipland.ir/shop-resources/x/shop-logos/enamad.png';
        $issues = [];
        foreach (range(1, 4) as $n) {
            $issues[] = ['page' => null, 'code' => 'img_alt_missing', 'details' => ['images' => $n === 1 ? [$badge, '/p1.jpg'] : [$badge], 'count' => $n === 1 ? 2 : 1]];
            $issues[] = ['page' => null, 'code' => 'title_long', 'details' => ['value' => 'عطر ادکلن تام فورد '.$n.' | '.$shop]];
            $issues[] = ['page' => null, 'code' => 'broken_external_link', 'details' => ['links' => $n === 1 ? ['https://eitaa.ir/x', 'https://dead.example/a'] : ['https://eitaa.ir/x']]];
        }
        $issues[] = ['page' => null, 'code' => 'title_long', 'details' => ['value' => str_repeat('خیلی بلند ', 7).' | '.$shop]];

        $result = app(SeoAuditService::class)->collapseTemplateIssues($issues, $home, 4);
        $codes = array_count_values(array_column($result, 'code'));

        // نماد فوتر روی هر ۴ صفحه = یک ایراد سایت؛ تصویر خود صفحه‌ی ۱ می‌ماند
        $this->assertSame(1, $codes['img_alt_missing']);
        $this->assertSame(['/p1.jpg'], collect($result)->firstWhere('code', 'img_alt_missing')['details']['images']);
        $this->assertSame([$badge], collect($result)->firstWhere('code', 'site_template_img_alt')['details']['images']);
        // نام ۴۷ کاراکتری: فقط عنوانی می‌ماند که خودش (بدون نام فروشگاه) از ۶۰ گذشته
        $this->assertSame(1, $codes['title_long']);
        $this->assertSame(4, collect($result)->firstWhere('code', 'site_name_title_long')['details']['pages']);
        // لینک خراب فوتر (ایتا) یک ایراد سایت است؛ لینک خراب خود صفحه می‌ماند
        $this->assertSame(['https://eitaa.ir/x'], collect($result)->firstWhere('code', 'site_template_broken_link')['details']['links']);
        $this->assertSame([['links' => ['https://dead.example/a']]], array_column(array_values(array_filter($result, fn ($i) => $i['code'] === 'broken_external_link')), 'details'));

        // وردپرس با افزونه: تصویر و عنوان از افزونه رفع می‌شوند و دست نمی‌خورند؛ فقط لینک قالب جمع می‌شود
        $wp = array_count_values(array_column(app(SeoAuditService::class)->collapseTemplateIssues($issues, $home, 4, false), 'code'));
        $this->assertSame(4, $wp['img_alt_missing']);
        $this->assertSame(5, $wp['title_long']);
        $this->assertSame(1, $wp['site_template_broken_link']);
    }

    public function test_images_whose_space_is_reserved_are_not_missing_dimensions(): void
    {
        $html = '<html><head><title>صفحه‌ی آزمایشی برای تصویرهای قالب فروشگاه</title></head><body><h1>x</h1>'
            .'<img height="30" class="w-auto h-[30px] shop-logo" alt="لوگو" src="/logo.jpeg">'
            .'<img style="aspect-ratio:3168 / 1344" class="w-full" alt="بنر" src="/banner.jpeg">'
            .'<img height="200" class="h-auto" alt="بی‌جا" src="/auto.jpeg">'
            .'<img alt="بی‌ابعاد" src="/plain.jpeg"></body></html>';
        $analyzer = new PageAnalyzer;
        $issues = $analyzer->issues('https://x.ir/p', $analyzer->analyze('https://x.ir/p', $html), strlen($html), 200, false);

        $this->assertSame(['https://x.ir/auto.jpeg', 'https://x.ir/plain.jpeg'], $issues['img_no_dimensions']['images']);
    }

    public function test_anti_bot_cookie_wall_is_passed_like_a_browser(): void
    {
        config(['seobot.audit.delay_ms' => 0, 'seobot.crawler.relay.enabled' => false]);
        // آروان‌کلاد: بدون کوکی ۳۰۷ به همان آدرس با Set-Cookie؛ با کوکی پاسخ واقعی
        $wall = fn ($ok) => fn ($request) => str_contains($request->header('Cookie')[0] ?? '', '__arcsco=ok')
            ? $ok
            : Http::response('', 307, ['Location' => $request->url(), 'Set-Cookie' => '__arcsco=ok; Path=/; Max-Age=120; Domain=shield.ir']);
        $html = ['Content-Type' => 'text/html; charset=utf-8'];
        $page = Http::response('<html lang="fa"><head><title>چاپ کارت ویزیت و تراکت | کارن پرینت</title><meta name="description" content="چاپ آنلاین کارت ویزیت، تراکت و بروشور با کیفیت بالا و ارسال سریع به سراسر کشور؛ سفارش آسان و قیمت مناسب."></head><body><h1>کارن پرینت</h1><a href="/about">درباره</a></body></html>', 200, $html);
        Http::fake([
            'https://shield.ir/robots.txt' => $wall(Http::response("User-agent: *\nSitemap: https://shield.ir/sitemap_index.xml", 200, ['Content-Type' => 'text/plain'])),
            'https://shield.ir/sitemap_index.xml' => $wall(Http::response("\xEF\xBB\xBF".'<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://shield.ir/</loc></url><url><loc>https://shield.ir/about</loc></url></urlset>', 200, ['Content-Type' => 'text/xml'])),
            'https://shield.ir/sevof-check-*' => $wall(Http::response('nf', 404, $html)),
            'http://shield.ir/' => $wall(Http::response('', 301, ['Location' => 'https://shield.ir/'])),
            'https://www.shield.ir/' => $wall(Http::response('', 301, ['Location' => 'https://shield.ir/'])),
            'https://shield.ir/*' => $wall($page),
            '*' => Http::response('', 404),
        ]);
        $site = Site::create(['user_id' => User::factory()->create()->id, 'domain' => 'shield.ir', 'url' => 'https://shield.ir']);
        Bus::fake();
        $service = app(SeoAuditService::class);

        $audit = $service->start($site, 20);
        for ($i = 0; $i < 10 && $service->step($audit->refresh()); $i++);
        $audit->refresh();

        $this->assertSame(SeoAudit::STATUS_DONE, $audit->status, (string) $audit->error);
        $this->assertNotNull($audit->site_checks['robots'], 'robots.txt پشت دیوار هم خوانده می‌شود');
        $this->assertTrue($audit->site_checks['sitemap_found']);
        $this->assertSame(2, $audit->site_checks['sitemap_urls']);
        $this->assertTrue($audit->site_checks['http_redirects_to_https']);
        $this->assertSame([200], $audit->pages()->pluck('status_code')->unique()->values()->all());
        $this->assertSame([], $audit->issues()->where('code', 'like', '%redirect%')->pluck('code')->all(), 'دیوار ضدربات ریدایرکت حساب نمی‌شود');
        $this->assertFalse($audit->issues()->whereIn('code', ['site_sitemap_missing', 'site_robots_missing'])->exists());

        // خزش موازی هم (اسکنر تازه، بدون کوکی) از دیوار رد می‌شود
        $fresh = app()->build(SeoAuditService::class);
        $many = (new \ReflectionMethod($fresh, 'fetchMany'))->invoke($fresh, ['https://shield.ir/', 'https://shield.ir/about']);
        $this->assertSame([200, 200], array_column($many, 'status'));
        $this->assertSame([[], []], array_column($many, 'redirects'));
    }

    public function test_plugin_updated_inside_wordpress_is_seen_without_waiting_for_the_ping(): void
    {
        Bus::fake();
        $user = User::factory()->create();
        $site = Site::create(['user_id' => $user->id, 'domain' => 'shop.ir', 'url' => 'https://shop.ir']);
        SiteConnection::forceCreate(['site_id' => $site->id, 'status' => 'connected', 'wp_url' => 'https://shop.ir', 'plugin_version' => '1.0.0',
            'api_key' => 'k', 'client_id' => 'c', 'client_secret' => 's']);
        Http::fake(['shop.ir/*' => Http::response(['plugin_version' => '1.1.1', 'wp_version' => '6.8', 'status' => 'healthy'])]);

        $this->assertTrue(app(SiteSeoService::class)->outdated($site, SiteSeoService::LATEST_VERSION));
        $this->actingAs($user, 'sanctum')->postJson("/api/v1/sites/{$site->token}/seo-audit/plugin/refresh")->assertOk()
            ->assertJsonPath('data.version', '1.1.1')->assertJsonPath('data.needs_update', false);
        $this->assertSame('1.1.1', $site->connection()->first()->plugin_version);
        $this->assertSame('6.8', $site->connection()->first()->wp_version);

        $this->actingAs(User::factory()->create(), 'sanctum')->postJson("/api/v1/sites/{$site->token}/seo-audit/plugin/refresh")->assertForbidden();
    }
}
