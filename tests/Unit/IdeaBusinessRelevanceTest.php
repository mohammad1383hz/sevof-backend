<?php

namespace Tests\Unit;

use App\Services\AI\TopicMatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * صافی «موضوع به کار این کسب‌وکار می‌آید؟» — تیکت ۴۴۲: سایت تشریفات مشهد، مقاله‌ی «مسجد المهدی فلسطین مشهد کجاست».
 * خودِ داوری مدل است؛ اینجا نقشه‌ی پاسخ به ایده‌ها و رفتار در خطا تست می‌شود.
 */
class IdeaBusinessRelevanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('RAND', fn () => mt_rand());
        Schema::create('gapgpt', function (Blueprint $t) {
            $t->id();
            $t->string('api_key');
            $t->string('base_url');
            $t->string('status');
            $t->unsignedInteger('active_requests')->default(0);
            $t->timestamps();
        });
        DB::table('gapgpt')->insert(['api_key' => 'k1', 'base_url' => 'https://ai.test/v1', 'status' => 'active']);
    }

    private function titles(): array
    {
        return [
            'قیمت تشریفات مجالس در مشهد',
            'مسجد المهدی فلسطین مشهد کجاست (search: مسجد المهدی فلسطین مشهد)',
            'راهنمای انتخاب منوی پذیرایی ترحیم',
        ];
    }

    public function test_place_of_someone_else_is_dropped_and_the_rest_kept(): void
    {
        Http::fake(['ai.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'results' => [
                ['n' => 0, 'keep' => true, 'why' => 'own service in its city'],
                ['n' => 1, 'keep' => false, 'why' => 'address of a mosque'],
                // ایده‌ی ۲ عمداً در پاسخ نیست: نبودنش نباید حذفش کند
            ],
        ])]]]])]);

        $this->assertSame(
            [0 => true, 1 => false, 2 => true],
            app(TopicMatcher::class)->servesBusiness($this->titles(), "Niche: تشریفات و خدمات مجالس در مشهد")
        );
    }

    public function test_judge_failure_keeps_every_idea(): void
    {
        Http::fake(['ai.test/*' => Http::response('nope', 500)]);

        $this->assertNull(app(TopicMatcher::class)->servesBusiness($this->titles(), 'Niche: تشریفات مجالس'));
    }
}
