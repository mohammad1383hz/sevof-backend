<?php

namespace Tests\Feature;

use App\Models\ArticleIdea;
use App\Models\Site;
use App\Models\User;
use App\Models\WebsiteEntity;
use App\Services\AI\ArticleWriterService;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** «درباره‌ی X مقاله بنویس» در چت: متن در گفتگو نوشته نمی‌شود؛ موضوع ساخته/انتخاب می‌شود تا فرانت تولید مقاله را باز کند. */
class ContentChatWriteArticleTest extends TestCase
{
    private User $user;

    private Site $site;

    private array $decision = [];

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
        ]]);
        foreach (['users', 'sites'] as $table) {
            if (! Schema::hasColumn($table, 'token')) {
                Schema::table($table, fn ($t) => $t->string('token')->nullable());
            }
        }
        Schema::table('sites', fn ($t) => $t->softDeletes());
        Schema::create('website_entities', function ($t) {
            $t->id();
            $t->foreignId('website_id');
            $t->json('primary_entity')->nullable();
            $t->json('core_entities')->nullable();
            $t->timestamps();
        });
        Schema::create('article_ideas', function ($t) {
            $t->id();
            $t->string('token')->nullable();
            $t->foreignId('website_id');
            $t->unsignedTinyInteger('batch')->default(1);
            $t->string('source')->default('user');
            $t->string('title');
            $t->string('meta_description')->nullable();
            $t->string('hook')->nullable();
            $t->string('entity_name');
            $t->string('entity_scope')->default('core');
            $t->string('entity_type')->nullable();
            $t->string('search_intent')->nullable();
            $t->string('target_url')->nullable();
            $t->string('target_url_title')->nullable();
            $t->json('category')->nullable();
            $t->json('tags')->nullable();
            $t->json('outline')->nullable();
            $t->unsignedTinyInteger('priority')->default(50);
            $t->string('status')->default('suggested');
            $t->json('ai_raw_response')->nullable();
            $t->unsignedTinyInteger('seo_score')->nullable();
            $t->json('score_breakdown')->nullable();
            $t->json('serp_data')->nullable();
            $t->timestamp('scored_at')->nullable();
            $t->string('scoring_error')->nullable();
            $t->boolean('autopilot_excluded')->default(false);
            $t->boolean('awaiting_approval')->default(false);
            $t->timestamps();
        });
        Schema::create('articles', function ($t) {
            $t->id();
            $t->string('token')->nullable();
            $t->foreignId('website_id');
            $t->foreignId('article_idea_id')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->default('pending');
            $t->timestamps();
        });
        Schema::create('article_idea_related_links', function ($t) {
            $t->id();
            $t->foreignId('article_idea_id');
            $t->string('url')->nullable();
            $t->string('title')->nullable();
            $t->integer('match_score')->nullable();
            $t->timestamps();
        });

        $this->user = User::forceCreate(['name' => 'u', 'email' => 'u@example.test', 'password' => 'x']);
        $this->site = Site::forceCreate(['user_id' => $this->user->id, 'domain' => 'tour.test', 'url' => 'https://tour.test']);
        WebsiteEntity::create(['website_id' => $this->site->id, 'primary_entity' => ['name' => 'تور پرو', 'type' => 'service']]);

        $subscriptions = Mockery::mock(SubscriptionService::class);
        $subscriptions->shouldReceive('hasAvailableCredit')->andReturn(true);
        $subscriptions->shouldReceive('hasActivePaidPlan')->andReturn(true);
        $this->app->instance(SubscriptionService::class, $subscriptions);

        $writer = Mockery::mock(ArticleWriterService::class);
        $writer->shouldReceive('chat')->andReturnUsing(fn () => $this->decision);
        $this->app->instance(ArticleWriterService::class, $writer);
    }

    private function send(array $decision)
    {
        $this->decision = $decision + ['intent' => 'chat', 'article_id' => null, 'idea_id' => null, 'topic' => null, 'instructions' => null, 'reply' => ''];

        return $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/sites/{$this->site->token}/chat-sessions/assistant", ['message' => 'مقاله بنویس']);
    }

    public function test_a_new_topic_becomes_an_idea_with_the_users_instructions(): void
    {
        $res = $this->send([
            'intent' => 'write_article',
            'topic' => 'هوکاچینا کجاست؟ راهنمای سفر به واحه هوکاچینا پرو',
            'instructions' => 'هتل‌ها: Hotel Las Dunas، Casa Andina Standard Ica; لحن رسمی',
            'reply' => '# متن مقاله که نباید نشان داده شود',
        ])->assertOk();

        $idea = ArticleIdea::sole();
        $this->assertSame('هوکاچینا کجاست؟ راهنمای سفر به واحه هوکاچینا پرو', $idea->title);
        $this->assertSame(0, $idea->batch);
        $this->assertSame('تور پرو', $idea->entity_name);
        $res->assertJsonPath('intent', 'write_article')
            ->assertJsonPath('idea.id', $idea->token)
            ->assertJsonPath('instructions', 'هتل‌ها: Hotel Las Dunas، Casa Andina Standard Ica; لحن رسمی');
        $this->assertStringNotContainsString('# متن مقاله', $res->json('reply'));
    }

    public function test_an_existing_suggested_idea_is_picked_instead_of_a_new_one(): void
    {
        $idea = ArticleIdea::create(['website_id' => $this->site->id, 'title' => 'بهترین زمان سفر به پرو', 'entity_name' => 'تور پرو', 'status' => 'suggested']);

        $this->send(['intent' => 'write_article', 'idea_id' => $idea->id])
            ->assertOk()
            ->assertJsonPath('idea.id', $idea->token);
        $this->assertSame(1, ArticleIdea::count());
    }

    public function test_no_topic_asks_for_one_and_creates_nothing(): void
    {
        $this->send(['intent' => 'write_article'])->assertOk()->assertJsonPath('intent', 'chat');
        $this->assertSame(0, ArticleIdea::count());
    }
}
