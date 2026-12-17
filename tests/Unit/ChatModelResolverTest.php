<?php

namespace Tests\Unit;

use App\Services\AI\ChatModelResolver;
use PHPUnit\Framework\TestCase;

class ChatModelResolverTest extends TestCase
{
    private const PRO = ChatModelResolver::PRO_API_MODEL;

    private const FREE = ChatModelResolver::FREE_API_MODEL;

    public function test_pro_model_only_for_paid_users(): void
    {
        $this->assertSame(self::PRO, ChatModelResolver::resolve('sevof-2-pro', true));
        $this->assertSame(self::FREE, ChatModelResolver::resolve('sevof-2-pro', false));
    }

    public function test_paid_user_gets_mini_only_when_explicitly_chosen(): void
    {
        $this->assertSame(self::FREE, ChatModelResolver::resolve('sevof-mini', true));
        $this->assertSame(self::PRO, ChatModelResolver::resolve('something-else', true));
        $this->assertSame(self::PRO, ChatModelResolver::resolve(null, true));
    }

    public function test_free_user_always_gets_mini(): void
    {
        $this->assertSame(self::FREE, ChatModelResolver::resolve(null, false));
        $this->assertSame(self::FREE, ChatModelResolver::resolve('gpt-5.6-luna', false));
    }

    public function test_legacy_ids_still_resolve(): void
    {
        $this->assertSame(self::PRO, ChatModelResolver::resolve('youtix-2-pro', true));
        $this->assertSame(self::FREE, ChatModelResolver::resolve('youtix-mini', true));
        $this->assertSame(self::PRO, ChatModelResolver::resolve('gpt-5.4-mini', true));
        $this->assertSame(self::PRO, ChatModelResolver::resolve('gpt-5.6-luna', true));
        $this->assertSame(self::FREE, ChatModelResolver::resolve('gpt-5-nano', true));
    }
}
