<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Products\PageProduct\PageProductContentGeneratorService;
use App\Services\TokenUsageService;
use GuzzleHttp\Psr7\Response as Psr;
use Illuminate\Http\Client\Response;
use Tests\TestCase;

class ProductShortStyleSampleTest extends TestCase
{
    public function test_store_short_samples_reach_ai_only_when_short_description_is_generated(): void
    {
        $generator = new class($this->createMock(TokenUsageService::class)) extends PageProductContentGeneratorService
        {
            public array $input = [];

            protected function callGapgptChat(array $payload, int $timeout = 90, string $path = '/chat/completions'): Response
            {
                $this->input = json_decode($payload['messages'][1]['content'], true);

                return new Response(new Psr(200, [], json_encode(['choices' => [['message' => ['content' => json_encode([
                    'short_description' => '<ul><li>فک عاج دار</li></ul>',
                    'tags' => ['انبر'],
                ])]]]])));
            }
        };

        $snapshot = ['name' => 'انبر کلاغی', 'short_style_samples' => ['<ul class="x"><li style="a">سایز 10 اینچ</li></ul>']];

        $out = $generator->generate($snapshot, ['short_description'], new User);
        $this->assertSame(['<ul><li>سایز 10 اینچ</li></ul>'], $generator->input['store_short_samples']);
        $this->assertSame('<ul><li>فک عاج دار</li></ul>', $out['short_description']);

        $generator->generate($snapshot, ['tags'], new User);
        $this->assertArrayNotHasKey('store_short_samples', $generator->input);
    }
}
