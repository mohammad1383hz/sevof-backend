<?php

namespace Tests\Feature;

use App\Models\EmailVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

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
}
