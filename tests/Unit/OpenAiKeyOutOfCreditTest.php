<?php

namespace Tests\Unit;

use App\Services\Image\OpenAiClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** ۸ آذر: یکی از کلیدهای OpenAI اعتبار نداشت و انتخاب تصادفی مدام به همان می‌خورد. */
class OpenAiKeyOutOfCreditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Schema::create('gapgpt', function ($t) {
            $t->id();
            $t->string('api_key');
            $t->string('base_url');
            $t->string('status');
        });
        DB::table('gapgpt')->insert([
            ['api_key' => 'sk-empty', 'base_url' => 'https://api.openai.com/v1', 'status' => 'active'],
            ['api_key' => 'sk-good', 'base_url' => 'https://api.openai.com/v1', 'status' => 'active'],
        ]);
    }

    public function test_a_key_without_credit_is_skipped_and_the_next_call_uses_another(): void
    {
        Http::fake(function ($request) {
            return str_contains($request->header('Authorization')[0] ?? '', 'sk-empty')
                ? Http::response(['error' => ['message' => 'You have no credits remaining. Add credits to continue.', 'code' => null]], 429)
                : Http::response(['data' => [['b64_json' => base64_encode('img')]], 'output_format' => 'webp'], 200);
        });
        $client = new OpenAiClient;

        // هر بار کلید تصادفی است؛ حداکثر یک بار به کلید خالی می‌خورد و از آن به بعد کنار گذاشته می‌شود
        $failures = 0;
        for ($i = 0; $i < 6; $i++) {
            try {
                $client->generate('a bottle', 30, '1:1');
            } catch (RuntimeException $e) {
                $failures++;
                $this->assertStringContainsString('http_status:429', $e->getMessage());
                $this->assertStringNotContainsString('quota', $e->getMessage());
            }
        }

        $this->assertLessThanOrEqual(1, $failures);
    }

    public function test_no_key_with_credit_left_says_so(): void
    {
        DB::table('gapgpt')->where('api_key', 'sk-good')->update(['status' => 'inactive']);
        Http::fake(['*' => Http::response(['error' => ['message' => 'You have no credits remaining.']], 429)]);
        $client = new OpenAiClient;

        try { $client->generate('x', 30); } catch (RuntimeException) {}

        $this->expectExceptionMessage('no active key with credit');
        $client->generate('x', 30);
    }
}
