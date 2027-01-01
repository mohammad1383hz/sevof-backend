<?php

namespace Tests\Feature;

use App\Models\EmailVerification;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Only this feature's tables (RefreshDatabase would keep a full in-memory schema for later tests).
        $this->artisan('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2025_07_26_192516_create_personal_access_tokens_table.php',
            'database/migrations/2026_07_04_000001_update_users_for_seobot.php',
            'database/migrations/2026_09_07_223836_add_admin_fields_to_users_table.php',
            'database/migrations/2026_09_09_212335_create_email_verifications_table.php',
            'database/migrations/2027_01_01_000001_add_theme_to_users_table.php',
        ]]);
    }

    public function test_email_added_after_verification_and_name_optional(): void
    {
        Mail::fake();
        $user = User::create(['email' => 'old@example.com', 'email_verified_at' => now()]);
        User::create(['email' => 'taken@example.com']);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/profile/email/send', ['email' => 'taken@example.com'])->assertStatus(422);
        $this->postJson('/api/v1/auth/profile/email/send', ['email' => 'New@Example.com'])->assertOk();
        $code = EmailVerification::where('email', 'new@example.com')->value('code');

        $this->postJson('/api/v1/auth/profile/email/verify', ['email' => 'new@example.com', 'code' => $code])
            ->assertOk()->assertJsonPath('user.email', 'new@example.com');
        $this->assertNotNull($user->fresh()->email_verified_at);

        $this->patchJson('/api/v1/auth/profile', ['name' => ' Ana '])->assertJsonPath('user.name', 'Ana');
        $this->patchJson('/api/v1/auth/profile', ['name' => ''])->assertJsonPath('user.name', null);
    }

    public function test_theme_is_saved_without_touching_the_name(): void
    {
        $user = User::create(['email' => 'ana@example.com', 'name' => 'Ana']);
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/profile', ['theme' => 'dark'])
            ->assertOk()->assertJsonPath('user.theme', 'dark')->assertJsonPath('user.name', 'Ana');
        $this->patchJson('/api/v1/auth/profile', ['name' => 'Ana R'])->assertJsonPath('user.theme', 'dark');

        $this->patchJson('/api/v1/auth/profile', ['theme' => 'purple'])->assertStatus(422);
        $this->assertSame('dark', $user->fresh()->theme);
    }
}
