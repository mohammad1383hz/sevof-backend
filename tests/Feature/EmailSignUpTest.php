<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailSignUpTest extends TestCase
{
    private const URL = '/api/v1/auth/email/login';

    protected function setUp(): void
    {
        parent::setUp();

        // Only this feature's tables (see ProfileTest).
        $this->artisan('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_07_04_000001_update_users_for_seobot.php',
            'database/migrations/2026_09_07_223836_add_admin_fields_to_users_table.php',
            'database/migrations/2026_08_20_000001_create_user_login_logs_table.php',
            'database/migrations/2026_09_09_212335_create_email_verifications_table.php',
            'database/migrations/2027_01_01_000001_add_theme_to_users_table.php',
        ]]);
        Mail::fake();
    }

    public function test_sign_up_creates_an_account_and_sends_a_code(): void
    {
        $this->postJson(self::URL, ['email' => 'New@Example.com', 'password' => 'long-enough', 'intent' => 'signup'])
            ->assertOk()->assertJsonPath('status', 'verification_required');

        $this->assertDatabaseHas('users', ['email' => 'new@example.com', 'email_verified_at' => null]);
    }

    public function test_sign_in_with_an_unknown_email_creates_nothing(): void
    {
        $this->postJson(self::URL, ['email' => 'typo@example.com', 'password' => 'long-enough', 'intent' => 'login'])
            ->assertStatus(404)->assertJsonPath('code', 'account_missing');

        $this->assertDatabaseMissing('users', ['email' => 'typo@example.com']);
    }

    public function test_sign_up_with_a_taken_email_points_to_sign_in(): void
    {
        $user = User::create(['email' => 'taken@example.com', 'password' => Hash::make('the-real-one')]);

        $this->postJson(self::URL, ['email' => 'taken@example.com', 'password' => 'something-else', 'intent' => 'signup'])
            ->assertStatus(409)->assertJsonPath('code', 'account_exists');

        $this->assertTrue(Hash::check('the-real-one', $user->fresh()->password));
    }

    public function test_clients_without_an_intent_still_create_an_account(): void
    {
        $this->postJson(self::URL, ['email' => 'older@example.com', 'password' => 'long-enough'])
            ->assertOk()->assertJsonPath('status', 'verification_required');
    }

    public function test_google_drops_a_password_set_before_the_email_was_verified(): void
    {
        config(['seobot.google.client_id' => 'sevof-client']);
        Http::fake(['oauth2.googleapis.com/*' => Http::response([
            'aud' => 'sevof-client', 'sub' => 'g-1', 'email' => 'owner@example.com', 'email_verified' => 'true',
        ])]);
        $user = User::create(['email' => 'owner@example.com', 'password' => Hash::make('set-by-someone')]);

        app(\App\Services\Auth\GoogleAuthService::class)->authenticate('token');

        $this->assertNull($user->fresh()->password);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }
}
