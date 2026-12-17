<?php

namespace Tests\Feature;

use App\Jobs\ApplyArticleRefreshJob;
use App\Models\Article;
use App\Models\ArticleRefresh;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** انتشار بازنویسی با گزینه‌ی «عنوان و توضیح گوگل فعلی حفظ شود». */
class RefreshKeepMetaTest extends TestCase
{
    private Site $site;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->timestamps();
        });
        Schema::create('sites', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('user_id');
            $t->string('domain');
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('articles', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('website_id');
            $t->string('title');
            $t->string('meta_title')->nullable();
            $t->text('meta_description')->nullable();
            $t->timestamps();
        });
        Schema::create('site_wordpress_articles', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('site_id');
            $t->string('title');
            $t->text('url')->nullable();
            $t->timestamps();
        });
        Schema::create('article_refreshes', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->nullable()->unique();
            $t->unsignedBigInteger('site_id');
            $t->string('source')->default('article');
            $t->unsignedBigInteger('article_id')->nullable();
            $t->unsignedBigInteger('wordpress_article_id')->nullable();
            $t->string('status');
            $t->string('trigger')->default('manual');
            $t->string('reason');
            $t->string('stage')->nullable();
            $t->timestamp('stage_started_at')->nullable();
            $t->json('metrics')->nullable();
            $t->json('queries')->nullable();
            $t->text('summary')->nullable();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->decimal('credit_used', 12, 4)->default(0);
            $t->text('error')->nullable();
            $t->timestamp('applied_at')->nullable();
            $t->timestamps();
        });

        $this->user = User::forceCreate(['name' => 'u', 'email' => 'u@example.test', 'password' => 'x']);
        $this->site = Site::create(['user_id' => $this->user->id, 'domain' => 'shop.test']);
        Bus::fake();
    }

    private function refresh(): ArticleRefresh
    {
        $article = Article::create(['website_id' => $this->site->id, 'title' => 'قیمت فلاش تانک 2024']);

        return ArticleRefresh::create([
            'site_id' => $this->site->id,
            'article_id' => $article->id,
            'status' => ArticleRefresh::STATUS_READY,
            'reason' => ArticleRefresh::REASON_MANUAL,
            'before' => ['meta' => ['title' => 'قیمت فلاش تانک 2024', 'meta_title' => 'عنوان قبلی', 'meta_description' => 'توضیح قبلی'], 'sections' => []],
            'after' => ['meta' => ['title' => 'قیمت فلاش تانک 2026', 'meta_title' => 'عنوان تازه', 'meta_description' => 'توضیح تازه'], 'sections' => []],
        ]);
    }

    public function test_keep_meta_drops_google_title_and_description_but_keeps_the_article_title(): void
    {
        $refresh = $this->refresh();

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/sites/{$this->site->token}/article-refreshes/{$refresh->token}/apply", ['keep_meta' => true])
            ->assertStatus(202);

        $this->assertSame(['title' => 'قیمت فلاش تانک 2026'], $refresh->fresh()->after['meta']);
        Bus::assertDispatched(ApplyArticleRefreshJob::class);
    }

    public function test_without_the_option_the_proposed_meta_is_kept(): void
    {
        $refresh = $this->refresh();

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/sites/{$this->site->token}/article-refreshes/{$refresh->token}/apply")
            ->assertStatus(202);

        $this->assertSame(['title', 'meta_title', 'meta_description'], array_keys($refresh->fresh()->after['meta']));
    }
}
