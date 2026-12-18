<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Enums\AuthEventType;
use App\Modules\Identity\Models\AuthenticationEvent;
use App\Modules\Identity\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    #[Test]
    public function a_user_can_sign_in_and_receives_permissions_but_no_internal_ids(): void
    {
        $user = $this->userWithPermissions(['dashboard.view', 'users.view'], ['email' => 'kasun@example.lk']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'KASUN@example.lk',
            'password' => UserFactory::PASSWORD,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $user->ulid)
            ->assertJsonPath('data.permissions', ['dashboard.view', 'users.view'])
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.organization_id');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('authentication_events', ['user_id' => $user->id, 'event' => AuthEventType::LoginSucceeded->value]);
    }

    #[Test]
    public function wrong_password_and_unknown_email_get_the_same_generic_error(): void
    {
        $this->userWithPermissions([], ['email' => 'known@example.lk']);

        $wrongPassword = $this->postJson('/api/v1/auth/login', ['email' => 'known@example.lk', 'password' => 'nope-nope-nope']);
        $unknownEmail = $this->postJson('/api/v1/auth/login', ['email' => 'ghost@example.lk', 'password' => 'nope-nope-nope']);

        $wrongPassword->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $unknownEmail->assertStatus(422);
        $this->assertSame($wrongPassword->json('errors'), $unknownEmail->json('errors'));
        $this->assertGuest('web');
        $this->assertSame(2, AuthenticationEvent::query()->where('event', AuthEventType::LoginFailed)->count());
    }

    #[Test]
    public function repeated_failures_lock_the_account_for_that_ip(): void
    {
        RateLimiter::clear('login:'.hash('sha256', 'victim@example.lk|127.0.0.1'));
        $this->userWithPermissions([], ['email' => 'victim@example.lk']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'victim@example.lk', 'password' => 'wrong-password-'.$i])->assertStatus(422);
        }

        // Even the correct password is refused while locked out.
        $this->postJson('/api/v1/auth/login', ['email' => 'victim@example.lk', 'password' => UserFactory::PASSWORD])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_LOGIN_ATTEMPTS');

        $this->assertDatabaseHas('authentication_events', ['email' => 'victim@example.lk', 'event' => AuthEventType::LoginLockedOut->value]);
    }

    #[Test]
    public function deactivated_users_cannot_sign_in(): void
    {
        $user = User::factory()->for($this->organization())->inactive()->create(['email' => 'gone@example.lk']);

        $this->postJson('/api/v1/auth/login', ['email' => 'gone@example.lk', 'password' => UserFactory::PASSWORD])
            ->assertStatus(403)
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');

        $this->assertGuest('web');
        $this->assertDatabaseHas('authentication_events', ['user_id' => $user->id, 'event' => AuthEventType::LoginBlockedInactive->value]);
    }

    #[Test]
    public function protected_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    #[Test]
    public function logout_invalidates_the_session(): void
    {
        $user = $this->userWithPermissions(['dashboard.view']);

        $this->actingAs($user)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertGuest('web');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertDatabaseHas('authentication_events', ['user_id' => $user->id, 'event' => AuthEventType::Logout->value]);
    }

    #[Test]
    public function a_session_of_a_user_deactivated_meanwhile_is_rejected(): void
    {
        $user = $this->userWithPermissions(['dashboard.view']);
        $this->actingAs($user);
        DB::table('users')->where('id', $user->id)->update(['status' => 'inactive']);
        $user->refresh();

        $this->getJson('/api/v1/auth/me')->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    #[Test]
    public function users_with_a_temporary_password_can_only_change_it(): void
    {
        $user = User::factory()->for($this->organization())->mustChangePassword()->create()->fresh();
        $user->givePermissionTo('dashboard.view');
        $this->actingAs($user);

        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.must_change_password', true);
        $this->getJson('/api/v1/dashboard/summary')->assertStatus(403)->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        $this->putJson('/api/v1/profile/password', [
            'current_password' => UserFactory::PASSWORD,
            'password' => 'Brand-New-Passw0rd',
            'password_confirmation' => 'Brand-New-Passw0rd',
        ])->assertOk();

        $this->assertFalse($user->fresh()->must_change_password);
        $this->getJson('/api/v1/dashboard/summary')->assertOk();
    }

    #[Test]
    public function passwords_are_hashed_with_argon2id(): void
    {
        $user = $this->userWithPermissions([]);

        $this->assertStringStartsWith('$argon2id$', $user->getAuthPassword());
    }
}
