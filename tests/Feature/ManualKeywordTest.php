<?php

namespace Tests\Feature;

use App\Models\EntityKeyword;
use App\Models\Site;
use App\Models\User;
use App\Models\WebsiteEntity;
use App\Services\Wp\ManualKeywordService;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManualKeywordTest extends TestCase
{
    private Site $site;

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
            'database/migrations/2026_07_27_183629_create_entity_keywords_table.php',
            'database/migrations/2026_11_23_200000_add_manual_to_entity_keywords.php',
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

        $user = User::forceCreate(['name' => 'u', 'email' => 'u@example.test', 'password' => 'x']);
        $this->site = Site::forceCreate(['user_id' => $user->id, 'domain' => 'shop.test', 'url' => 'https://shop.test']);
        WebsiteEntity::create([
            'website_id' => $this->site->id,
            'primary_entity' => ['name' => 'جاروبرقی صنعتی'],
            'core_entities' => [['name' => 'دستگاه اسکرابر'], ['name' => 'زمین شوی']],
        ]);
        EntityKeyword::create(['site_id' => $this->site->id, 'entity_scope' => 'primary', 'entity_name' => 'جاروبرقی صنعتی', 'base_keyword' => 'قیمت جاروبرقی صنعتی', 'total_relevance' => 900]);
    }

    public function test_keywords_are_added_to_the_matching_category_and_deduplicated(): void
    {
        $service = app(ManualKeywordService::class);

        $stats = $service->add($this->site->fresh(), [
            'قیمت اسکرابر سرنشین دار',
            ' قیمت   اسکرابر سرنشین دار ',   // same after cleanup
            'دستمال میکروفایبر',             // no category word → primary
            'قيمت جاروبرقي صنعتي',           // Arabic letters: already exists as an auto keyword → becomes manual
            '',
            str_repeat('خ', 121),
        ]);

        $this->assertSame(['added' => 3, 'duplicates' => 1, 'invalid' => 2], $stats);

        $rows = EntityKeyword::where('is_manual', true)->get()->keyBy('base_keyword');
        $this->assertSame('دستگاه اسکرابر', $rows['قیمت اسکرابر سرنشین دار']->entity_name);
        $this->assertSame('core', $rows['قیمت اسکرابر سرنشین دار']->entity_scope);
        $this->assertSame('جاروبرقی صنعتی', $rows['دستمال میکروفایبر']->entity_name);
        $this->assertTrue($rows->has('قیمت جاروبرقی صنعتی'));
        $this->assertSame(3, EntityKeyword::count()); // the auto row was converted, not duplicated
        $this->assertGreaterThan(900, $rows['دستمال میکروفایبر']->total_relevance);

        $again = $service->add($this->site->fresh(), ['قیمت اسکرابر سرنشین دار']);
        $this->assertSame(['added' => 0, 'duplicates' => 1, 'invalid' => 0], $again);

        $list = $service->list($this->site->fresh());
        $this->assertCount(3, $list['keywords']);
        $this->assertSame(['جاروبرقی صنعتی', 'دستگاه اسکرابر', 'زمین شوی'], array_column($list['entities'], 'name'));

        $this->assertTrue($service->delete($this->site, $rows['دستمال میکروفایبر']->id));
        $this->assertFalse($service->delete($this->site, $rows['دستمال میکروفایبر']->id));
        $this->assertCount(2, $service->list($this->site->fresh())['keywords']);
    }

    /** Same request the WordPress plugin sends: HMAC over client_id.timestamp.METHOD.path.body, body from wp_json_encode. */
    public function test_plugin_routes_add_list_and_delete_with_signed_requests(): void
    {
        $this->artisan('migrate', ['--path' => ['database/migrations/2026_07_21_000003_create_agent_request_logs_table.php']]);
        Schema::create('site_connections', function ($t) {
            $t->id();
            $t->foreignId('site_id');
            $t->string('status')->nullable();
            $t->string('api_key')->nullable();
            $t->string('client_id')->nullable();
            $t->text('client_secret')->nullable();
            $t->timestamps();
        });
        \App\Models\SiteConnection::create(['site_id' => $this->site->id, 'status' => 'connected', 'api_key' => 'k1', 'client_id' => 'c1', 'client_secret' => 's1']);

        $call = function (string $method, string $path, string $body = '') {
            $ts = (string) time();
            $headers = [
                'X-Agent-Key' => 'k1',
                'X-Timestamp' => $ts,
                'X-Signature' => hash_hmac('sha256', 'c1'.$ts.$method.$path.$body, 's1'),
                'Accept' => 'application/json',
                'CONTENT_TYPE' => 'application/json',
            ];

            return $this->call($method, '/'.$path, [], [], [], $this->transformHeadersToServerVars($headers), $body);
        };

        $add = $call('POST', 'api/agent/manual-keywords', json_encode(['keywords' => ['قیمت اسکرابر', 'زمین شوی برقی'], 'entity_name' => null, 'entity_scope' => null]));
        $add->assertCreated()->assertJsonPath('data.added', 2);

        $list = $call('GET', 'api/agent/manual-keywords');
        $list->assertOk()->assertJsonCount(2, 'data.keywords')->assertJsonCount(3, 'data.entities');
        $this->assertSame('زمین شوی', collect($list->json('data.keywords'))->firstWhere('keyword', 'زمین شوی برقی')['entity_name']);

        $bad = $call('POST', 'api/agent/manual-keywords', json_encode(['keywords' => ['x'], 'entity_name' => 'ساختگی', 'entity_scope' => 'core']));
        $bad->assertStatus(422)->assertJsonPath('message', "The selected category is not in the site's category list.");

        $id = $list->json('data.keywords.0.id');
        $call('DELETE', "api/agent/manual-keywords/{$id}")->assertOk();
        sleep(1); // same path+second would be the same signature, which the replay guard rejects
        $call('DELETE', "api/agent/manual-keywords/{$id}")->assertNotFound();

        $this->assertSame(1, EntityKeyword::where('is_manual', true)->count());
    }

    public function test_explicit_category_must_exist(): void
    {
        $service = app(ManualKeywordService::class);

        $service->add($this->site->fresh(), ['نظافت پارکینگ'], 'زمین شوی', 'core');
        $this->assertSame('زمین شوی', EntityKeyword::where('base_keyword', 'نظافت پارکینگ')->value('entity_name'));

        $this->expectException(ValidationException::class);
        $service->add($this->site->fresh(), ['چیزی'], 'دسته‌ی ساختگی', 'core');
    }

    /** پنل یوتیکس (بخش اتوماسیون): همان فهرست افزونه، فقط برای صاحب سایت. */
    public function test_site_owner_manages_the_list_from_the_panel(): void
    {
        $owner = User::find($this->site->user_id);
        $other = User::forceCreate(['name' => 'o', 'email' => 'o@example.test', 'password' => 'x']);
        $url = "/api/v1/sites/{$this->site->token}/manual-keywords";

        $this->actingAs($other, 'sanctum')->getJson($url)->assertForbidden();

        $this->actingAs($owner, 'sanctum')->postJson($url, ['keywords' => ['طراحی سایت در سبزوار', 'طراحی سایت در سبزوار']])
            ->assertCreated()->assertJsonPath('data.added', 1);

        $list = $this->actingAs($owner, 'sanctum')->getJson($url)->assertOk()->json('data.keywords');
        $this->assertSame(['طراحی سایت در سبزوار'], array_column($list, 'keyword'));

        $this->actingAs($other, 'sanctum')->deleteJson($url.'/'.$list[0]['id'])->assertForbidden();
        $this->actingAs($owner, 'sanctum')->deleteJson($url.'/'.$list[0]['id'])->assertOk();
        $this->assertSame(0, EntityKeyword::where('is_manual', true)->count());
    }
}
