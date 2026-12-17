<?php

namespace Tests\Unit;

use App\Models\Article;
use App\Models\Site;
use App\Support\RankMathChecks;
use Tests\TestCase;

class RankMathChecksTest extends TestCase
{
    public function test_alt_gets_keyword_once(): void
    {
        $this->assertSame('چسب سامان - روی میز', RankMathChecks::altWithKeyword('روی میز', 'چسب سامان'));
        $this->assertSame('عکس چسب سامان', RankMathChecks::altWithKeyword('عکس چسب سامان', 'چسب سامان'));
        $this->assertSame('چسب سامان', RankMathChecks::altWithKeyword('', 'چسب سامان'));
    }
}
