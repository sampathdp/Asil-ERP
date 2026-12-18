<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PasswordManagementTest extends TestCase
{
    #[Test]
    public function forgot_password_sends_a_link_to_the_frontend_without_revealing_accounts(): void
    {
        Notification::fake();
        $user = $this->userWithPermissions([], ['email' => 'nimal@example.lk']);

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nimal@example.lk'])->assertOk();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.lk'])->assertOk();

        $this->assertSame($known->json('message'), $unknown->json('message'));

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;

            return str_starts_with($url, 'http://localhost:3000/reset-password?token=');
        });
        Notification::assertCount(1);
    }

    #[Test]
    public function inactive_users_do_not_receive_reset_links(): void
    {
        Notification::fake();
        User::factory()->for($this->organization())->inactive()->create(['email' => 'off@example.lk']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'off@example.lk'])->assertOk();

        Notification::assertNothingSent();
    }

    #[Test]
    public function a_valid_token_resets_the_password_and_signs_out_all_sessions(): void
    {
        $user = $this->userWithPermissions([], ['email' => 'reset@example.lk']);
        DB::table('sessions')->insert(['id' => 'old-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'reset@example.lk',
            'token' => $token,
            'password' => 'Another-Strong-Pass1',
            'password_confirmation' => 'Another-Strong-Pass1',
        ])->assertOk();

        $this->assertTrue(Hash::check('Another-Strong-Pass1', $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'old-session']);
        $this->assertDatabaseHas('authentication_events', ['user_id' => $user->id, 'event' => 'password_reset_completed']);
    }

    #[Test]
    public function an_invalid_token_is_rejected(): void
    {
        $this->userWithPermissions([], ['email' => 'reset2@example.lk']);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'reset2@example.lk',
            'token' => 'not-a-real-token',
            'password' => 'Another-Strong-Pass1',
            'password_confirmation' => 'Another-Strong-Pass1',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    #[Test]
    public function weak_passwords_are_rejected(): void
    {
        $user = $this->userWithPermissions([]);

        $this->actingAs($user)->putJson('/api/v1/profile/password', [
            'current_password' => UserFactory::PASSWORD,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    #[Test]
    public function changing_password_requires_the_current_password_and_ends_other_sessions(): void
    {
        $user = $this->userWithPermissions([]);
        DB::table('sessions')->insert(['id' => 'other-device', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($user)->putJson('/api/v1/profile/password', [
            'current_password' => 'wrong-current',
            'password' => 'Valid-New-Password1',
            'password_confirmation' => 'Valid-New-Password1',
        ])->assertStatus(422)->assertJsonValidationErrors('current_password');

        $this->putJson('/api/v1/profile/password', [
            'current_password' => UserFactory::PASSWORD,
            'password' => 'Valid-New-Password1',
            'password_confirmation' => 'Valid-New-Password1',
        ])->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => 'other-device']);
    }

    #[Test]
    public function session_listing_never_exposes_raw_session_ids(): void
    {
        $user = $this->userWithPermissions([]);
        DB::table('sessions')->insert(['id' => 'secret-session-id', 'user_id' => $user->id, 'ip_address' => '10.0.0.9', 'payload' => '', 'last_activity' => time()]);

        $response = $this->actingAs($user)->getJson('/api/v1/profile/sessions')->assertOk();

        $this->assertStringNotContainsString('secret-session-id', $response->getContent());
        $handle = $response->json('data.sessions.0.id');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $handle);

        $this->deleteJson("/api/v1/profile/sessions/{$handle}")->assertOk();
        $this->assertDatabaseMissing('sessions', ['id' => 'secret-session-id']);
    }
}
