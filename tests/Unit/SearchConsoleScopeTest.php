<?php

namespace Tests\Unit;

use App\Models\GoogleSearchConsoleConnection;
use App\Services\GoogleSearchConsoleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** fiuget.ir: کاربر در صفحه‌ی گوگل تیک Search Console را نزد و فقط ایمیل اجازه داد. */
class SearchConsoleScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->timestamps();
        });
        Schema::create('sites', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('token')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('google_search_console_connections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('google_email')->nullable();
            $t->text('access_token')->nullable();
            $t->text('refresh_token')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->text('scope')->nullable();
            $t->string('status')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
        });
        DB::table('users')->insert(['id' => 1]);
        DB::table('sites')->insert(['id' => 1, 'user_id' => 1]);
    }

    private function complete(string $scope): void
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 't', 'expires_in' => 3600, 'scope' => $scope])]);
        $state = Crypt::encryptString(json_encode(['user_id' => 1, 'site_id' => 1, 'issued_at' => now()->timestamp]));

        app(GoogleSearchConsoleService::class)->completeAuthorization('code', $state);
    }

    public function test_email_only_consent_is_failed_with_a_clear_message(): void
    {
        try {
            $this->complete('https://www.googleapis.com/auth/userinfo.email openid');
            $this->fail('expected an exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tick every option', $e->getMessage());
        }

        $connection = GoogleSearchConsoleConnection::first();
        $this->assertSame('failed', $connection->status);
        $this->assertStringContainsString('Search Console', $connection->last_error);
    }

    public function test_full_consent_connects(): void
    {
        $this->complete('https://www.googleapis.com/auth/webmasters.readonly openid https://www.googleapis.com/auth/userinfo.email');

        $this->assertSame('connected', GoogleSearchConsoleConnection::first()->status);
    }
}
