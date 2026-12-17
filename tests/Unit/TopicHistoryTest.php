<?php

namespace Tests\Unit;

use App\Models\Site;
use App\Services\AI\ArticleIdeaService;
use App\Services\AI\TopicMatcher;
use App\Services\Products\ProductSeoIdeaService;
use App\Services\TopicHistory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** موضوع تازه نباید تکرار مقاله‌های خود سایت یا ایده‌های قبلی باشد؛ عنوان ماشینی کنار گذاشته می‌شود. */
class TopicHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('sites', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('user_id');
            $t->string('domain')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('site_wordpress_articles', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('site_id');
            $t->string('title');
            $t->boolean('managed')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        Schema::create('article_ideas', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('website_id');
            $t->string('title');
            $t->timestamps();
        });
        Schema::create('product_seo_ideas', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('site_id');
            $t->string('title');
            $t->timestamps();
        });

        DB::table('sites')->insert(['id' => 1, 'user_id' => 1, 'domain' => 'shop.ir']);
        $posts = [];
        foreach (range(1, 7) as $i) {
            $posts[] = ['site_id' => 1, 'title' => "پست شماره {$i} درباره گلدان", 'managed' => false, 'published_at' => "2026-0{$i}-01"];
        }
        $posts[] = ['site_id' => 1, 'title' => 'زمان کاشت گوجه فرنگی', 'managed' => false, 'published_at' => '2025-01-01'];
        // مقاله‌ی خود یوتیکس در فهرست «مقاله‌های خود سایت» نمی‌آید
        $posts[] = ['site_id' => 1, 'title' => 'مقاله‌ی یوتیکس', 'managed' => true, 'published_at' => '2026-10-01'];
        DB::table('site_wordpress_articles')->insert($posts);
        DB::table('product_seo_ideas')->insert(['site_id' => 1, 'title' => 'قیمت هدست گیمینگ JBL Quantum + خرید اصل']);
    }

    public function test_recent_posts_block_has_the_last_five_site_posts_only(): void
    {
        $block = app(TopicHistory::class)->recentPostsBlock(Site::find(1));

        $this->assertStringContainsString('پست شماره 7', $block);
        $this->assertStringContainsString('پست شماره 3', $block);
        $this->assertStringNotContainsString('پست شماره 2', $block);
        $this->assertStringNotContainsString('مقاله‌ی یوتیکس', $block);
    }

    public function test_article_idea_repeating_a_site_post_or_robotic_title_is_dropped(): void
    {
        $service = app(ArticleIdeaService::class);
        $kept = (fn () => $this->filterDuplicateIdeas(Site::find(1), [
            ['title' => 'زمان کاشت گوجه فرنگی: راهنمای کامل'],
            ['title' => 'گوجه فرنگی از صفر تا صد'],
            ['title' => 'اشتباهات رایج در آبیاری گوجه'],
        ]))->call($service);

        $this->assertSame(['اشتباهات رایج در آبیاری گوجه'], array_column($kept, 'title'));
    }

    public function test_borderline_title_goes_to_judge_with_only_its_closest_titles(): void
    {
        $asked = null;
        $this->app->instance(TopicMatcher::class, new class($asked) extends TopicMatcher
        {
            public function __construct(public &$asked) {}

            public function vectors(array $texts): array
            {
                return [];
            }

            public function sameTopic(array $items, ?Site $billTo = null): ?array
            {
                $this->asked = $items;

                return array_map(fn ($item) => str_contains($item['title'], 'گوجه'), $items);
            }
        });

        $kept = app(TopicHistory::class)->dropDuplicates(Site::find(1), [
            ['title' => 'بهترین فصل کاشت گوجه فرنگی در گلدان'],
            ['title' => 'نحوه انتخاب گلدان سفالی برای آپارتمان'],
        ], app(TopicHistory::class)->existingTitles(Site::find(1)), 'Test');

        $this->assertSame(['نحوه انتخاب گلدان سفالی برای آپارتمان'], array_column($kept, 'title'));
        // به داور فقط چند عنوانِ نزدیک می‌رسد، نه همه‌ی پست‌های سایت
        $this->assertContains('زمان کاشت گوجه فرنگی', $asked[0]['candidates']);
        $this->assertLessThanOrEqual(5, count($asked[0]['candidates']));
    }

    public function test_duplicate_idea_is_rewritten_instead_of_dropped(): void
    {
        $this->app->instance(TopicMatcher::class, new class extends TopicMatcher
        {
            public function __construct() {}

            public function vectors(array $texts): array
            {
                return [];
            }

            public function fixTitles(array $titles, ?Site $billTo = null): ?array
            {
                return $titles;
            }

            public function sameTopic(array $items, ?Site $billTo = null): ?array
            {
                // ایده‌ی اول (تکرار متنی) زاویه‌ی تازه می‌گیرد؛ دومی بازنویسی‌اش هم تکراری است
                return [
                    0 => ['title' => 'کود مناسب گوجه فرنگی در گلدان', 'meta_description' => 'متای تازه'],
                    1 => ['title' => 'زمان کاشت گوجه‌فرنگی', 'meta_description' => ''],
                ];
            }
        });

        $kept = app(TopicHistory::class)->dropDuplicates(Site::find(1), [
            ['title' => 'زمان کاشت گوجه فرنگی: راهنمای کامل', 'meta_description' => 'قدیمی', 'outline' => ['x']],
            ['title' => 'بهترین زمان کاشت گوجه فرنگی', 'meta_description' => 'قدیمی'],
        ], app(TopicHistory::class)->existingTitles(Site::find(1)), 'Test');

        // تکرارِ پستِ خود صاحب سایت بود: بازنویسی‌اش هم باید به تأیید او برسد، نه مستقیم به اتوماسیون
        $this->assertSame([['title' => 'کود مناسب گوجه فرنگی در گلدان', 'meta_description' => 'متای تازه', 'outline' => [], 'duplicate_of_site_post' => true]], $kept);
    }

    public function test_rewrite_of_a_previous_idea_is_not_marked_as_the_owners_post(): void
    {
        DB::table('article_ideas')->insert(['website_id' => 1, 'title' => 'آبیاری کاکتوس در زمستان']);

        $this->app->instance(TopicMatcher::class, new class extends TopicMatcher
        {
            public function __construct() {}

            public function vectors(array $texts): array
            {
                return [];
            }

            public function fixTitles(array $titles, ?Site $billTo = null): ?array
            {
                return $titles;
            }

            public function sameTopic(array $items, ?Site $billTo = null): ?array
            {
                return [0 => ['title' => 'خاک مناسب کاکتوس', 'meta_description' => 'متای تازه']];
            }
        });

        $kept = app(TopicHistory::class)->dropDuplicates(Site::find(1), [
            ['title' => 'آبیاری کاکتوس در فصل زمستان'],
        ], app(TopicHistory::class)->existingTitles(Site::find(1)), 'Test');

        $this->assertSame([['title' => 'خاک مناسب کاکتوس', 'duplicate_of_site_post' => false]], $kept);
    }

    public function test_long_tail_keyword_already_covered_by_a_post_is_not_sent_to_ai(): void
    {
        $kept = app(TopicHistory::class)->dropCoveredKeywords(
            [['base_keyword' => 'زمان کاشت گوجه فرنگی'], ['base_keyword' => 'گوجه فرنگی'], ['base_keyword' => 'هزینه کاشت گوجه فرنگی']],
            ['زمان کاشت گوجه‌فرنگی در بهار'],
        );

        $this->assertSame(['گوجه فرنگی', 'هزینه کاشت گوجه فرنگی'], array_column($kept, 'base_keyword'));
    }

    public function test_product_idea_repeating_a_previous_one_is_dropped_and_all_duplicates_fail(): void
    {
        $service = app(ProductSeoIdeaService::class);
        $call = fn (array $ideas) => (fn () => $this->dropDuplicateIdeas(Site::find(1), $ideas))->call($service);

        $kept = $call([
            ['title' => 'قیمت هدست گیمینگ JBL Quantum + خرید'],
            ['title' => 'راهنمای خرید هدست گیمینگ JBL Quantum برای گیمرها'],
        ]);
        $this->assertSame(['راهنمای خرید هدست گیمینگ JBL Quantum برای گیمرها'], array_column($kept, 'title'));

        $this->expectException(RuntimeException::class);
        $call([['title' => 'قیمت هدست گیمینگ JBL Quantum']]);
    }

    public function test_ungrammatical_title_is_fixed_or_dropped_before_duplicate_check(): void
    {
        $this->app->instance(TopicMatcher::class, new class extends TopicMatcher
        {
            public function __construct() {}

            public function vectors(array $texts): array
            {
                return [];
            }

            public function sameTopic(array $items, ?Site $billTo = null): ?array
            {
                return [];
            }

            public function fixTitles(array $titles, ?Site $billTo = null): ?array
            {
                return ['قیمت تعمیر جارو برقی', '', $titles[2]];
            }
        });

        $kept = app(TopicHistory::class)->fixGrammar(Site::find(1), [
            ['title' => 'جارو برقی تعمیر قیمت', 'hook' => 'h'],
            ['title' => 'جارو برقی موتور سیم'],
            ['title' => 'یخچال صدا علت'], // مدل درستش نکرد؛ قاعده‌ی متنی باز هم جلویش را می‌گیرد
        ], 'Test');

        $this->assertSame([['title' => 'قیمت تعمیر جارو برقی', 'hook' => 'h']], $kept);
    }

    public function test_when_grammar_model_is_down_keyword_salad_is_still_dropped(): void
    {
        $this->app->instance(TopicMatcher::class, new class extends TopicMatcher
        {
            public function __construct() {}

            public function fixTitles(array $titles, ?Site $billTo = null): ?array
            {
                return null;
            }
        });

        $kept = app(TopicHistory::class)->fixGrammar(Site::find(1), [['title' => 'جارو برقی تعمیر قیمت'], ['title' => 'قیمت تعمیر جارو برقی']], 'Test');

        $this->assertSame(['قیمت تعمیر جارو برقی'], array_column($kept, 'title'));
    }
}
