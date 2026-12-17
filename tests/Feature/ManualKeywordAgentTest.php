<?php

namespace Tests\Feature;

use App\Jobs\AgentWP\RunAgentArticleGenerationJob;
use App\Jobs\GenerateArticleIdeasJob;
use App\Jobs\StartArticleGenerationJob;
use App\Models\AgentSetting;
use App\Models\Article;
use App\Models\ArticleIdea;
use App\Models\EntityKeyword;
use App\Models\Site;
use App\Models\User;
use App\Models\WebsiteEntity;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ManualKeywordAgentTest extends TestCase
{
    private Site $site;

    private AgentSetting $setting;

    private EntityKeyword $manual;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            $this->markTestSkipped('needs sqlite :memory: (run with APP_CONFIG_CACHE pointing to a missing file)');
        }

        $this->artisan('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_07_04_000001_update_users_for_seobot.php',
            'database/migrations/2026_07_04_000003_create_sites_table.php',
            'database/migrations/2026_07_17_055439_article_ideas.php',
            'database/migrations/2026_07_27_183629_create_entity_keywords_table.php',
            'database/migrations/2026_07_27_183635_add_search_intent_to_article_ideas_table.php',
            'database/migrations/2026_07_28_021047_add_idea_generation_batch_to_sites_and_article_ideas_tables.php',
            'database/migrations/2026_09_11_052258_add_source_to_article_ideas_table.php',
            'database/migrations/2026_10_31_120000_add_autopilot_excluded_to_article_ideas_table.php',
            'database/migrations/2026_11_23_200000_add_manual_to_entity_keywords.php',
        ]]);

        Schema::table('sites', fn ($t) => $t->softDeletes());
        Schema::create('website_entities', function ($t) {
            $t->id();
            $t->foreignId('website_id');
            $t->json('primary_entity')->nullable();
            $t->json('core_entities')->nullable();
            $t->timestamps();
        });
        Schema::create('agent_settings', function ($t) {
            $t->id();
            $t->foreignId('site_id');
            $t->boolean('agent_enabled')->default(true);
            $t->boolean('image_generation_enabled')->default(false);
            $t->string('content_model')->nullable();
            $t->text('article_user_prompt')->nullable();
            $t->unsignedInteger('min_sections')->nullable();
            $t->unsignedInteger('max_sections')->nullable();
            $t->timestamps();
        });
        Schema::create('articles', function ($t) {
            $t->id();
            foreach (['title', 'meta_description', 'status', 'selected_model', 'image_model', 'image_user_prompt', 'article_user_prompt', 'source'] as $col) {
                $t->text($col)->nullable();
            }
            foreach (['article_idea_id', 'website_id', 'image_count', 'min_sections', 'max_sections'] as $col) {
                $t->unsignedBigInteger($col)->nullable();
            }
            $t->timestamps();
        });

        foreach (['users', 'sites', 'article_ideas', 'articles', 'agent_settings'] as $table) {
            if (! Schema::hasColumn($table, 'token')) {
                Schema::table($table, fn ($t) => $t->string('token')->nullable());
            }
        }
        $user = User::forceCreate(['name' => 'u', 'email' => 'u@example.test', 'password' => 'x']);
        $this->site = Site::forceCreate(['user_id' => $user->id, 'domain' => 'shop.test', 'url' => 'https://shop.test']);
        WebsiteEntity::create([
            'website_id' => $this->site->id,
            'primary_entity' => ['name' => 'جاروبرقی صنعتی'],
            'core_entities' => [['name' => 'دستگاه اسکرابر']],
        ]);
        $this->setting = AgentSetting::forceCreate(['site_id' => $this->site->id, 'agent_enabled' => true]);
        $this->manual = EntityKeyword::create([
            'site_id' => $this->site->id, 'entity_scope' => 'core', 'entity_name' => 'دستگاه اسکرابر',
            'base_keyword' => 'قیمت اسکرابر سرنشین دار', 'total_relevance' => 10, 'is_manual' => true,
        ]);

        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('hasAvailableCredit')->andReturn(true);
            $mock->shouldReceive('hasActivePaidPlan')->andReturn(false);
        });
    }

    public function test_an_unused_manual_keyword_gets_its_own_ideas_before_the_normal_rotation(): void
    {
        Bus::fake();

        app()->call([new RunAgentArticleGenerationJob($this->site, $this->setting), 'handle']);

        Bus::assertChained([
            fn (GenerateArticleIdeasJob $job) => str_contains($job->prompt, 'قیمت اسکرابر سرنشین دار')
                && $job->entityName === 'دستگاه اسکرابر' && $job->entityScope === 'core' && $job->source === 'agent',
            fn (RunAgentArticleGenerationJob $job) => $job->isRetryAfterIdeaGeneration
                && $job->manualKeywordId === $this->manual->id && $job->batch !== null,
        ]);
    }

    public function test_the_second_round_writes_from_that_batch_and_marks_the_keyword_used(): void
    {
        Bus::fake();
        ArticleIdea::forceCreate(['website_id' => $this->site->id, 'batch' => 1, 'title' => 'ایده‌ی قدیمی', 'entity_name' => 'دستگاه اسکرابر', 'entity_scope' => 'core', 'priority' => 99, 'status' => 'suggested']);
        $fresh = ArticleIdea::forceCreate(['website_id' => $this->site->id, 'batch' => 2, 'title' => 'قیمت اسکرابر سرنشین دار', 'entity_name' => 'دستگاه اسکرابر', 'entity_scope' => 'core', 'priority' => 50, 'status' => 'suggested']);

        $entity = ['name' => 'دستگاه اسکرابر', 'scope' => 'core'];
        app()->call([new RunAgentArticleGenerationJob($this->site, $this->setting, true, $entity, $this->manual->id, 2), 'handle']);

        $this->assertSame($fresh->id, (int) Article::value('article_idea_id'));
        $this->assertNotNull($this->manual->fresh()->used_at);
        Bus::assertDispatched(StartArticleGenerationJob::class);

        // used keyword is not picked again: the next run goes back to the normal rotation
        Bus::fake();
        app()->call([new RunAgentArticleGenerationJob($this->site->fresh(), $this->setting), 'handle']);
        Bus::assertNotDispatched(GenerateArticleIdeasJob::class, fn ($job) => str_contains($job->prompt, 'قیمت اسکرابر'));
    }

    public function test_a_failed_manual_round_still_writes_an_article_and_retries_the_keyword_later(): void
    {
        Bus::fake();
        ArticleIdea::forceCreate(['website_id' => $this->site->id, 'batch' => 1, 'title' => 'ایده‌ی دیگر', 'entity_name' => 'دستگاه اسکرابر', 'entity_scope' => 'core', 'priority' => 50, 'status' => 'suggested']);

        $entity = ['name' => 'دستگاه اسکرابر', 'scope' => 'core'];
        app()->call([new RunAgentArticleGenerationJob($this->site, $this->setting, true, $entity, $this->manual->id, 7), 'handle']);

        $this->assertSame(1, Article::count());
        $this->assertNull($this->manual->fresh()->used_at);
    }
}
