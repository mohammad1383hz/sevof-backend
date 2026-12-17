<?php

namespace Tests\Unit;

use App\Services\GoogleSearchConsoleService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SearchConsolePagingTest extends TestCase
{
    public function test_query_page_rows_are_read_page_by_page_past_the_api_row_limit(): void
    {
        $rows = fn (int $n, string $p) => array_map(fn ($i) => ['keys' => ["q{$p}{$i}", 'https://shop.ir/x']], range(1, $n));
        Http::fakeSequence()
            ->push(['rows' => $rows(25000, 'a')])
            ->push(['rows' => $rows(3, 'b')]);

        $method = new \ReflectionMethod(GoogleSearchConsoleService::class, 'queryAnalytics');
        $result = $method->invoke(app(GoogleSearchConsoleService::class), 'token', 'https://gsc.test/query', '2026-11-01', '2026-11-28', ['query', 'page']);

        $this->assertCount(25003, $result);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['startRow'] === 25000 && $request['rowLimit'] === 25000);
    }
}
