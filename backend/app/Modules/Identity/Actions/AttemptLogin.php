<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Enums\AuthEventType;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AuthEventRecorder;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Session (cookie) login for the first-party SPA.
 *
 * - Failed attempts are counted per (email, IP) and locked out after the
 *   configured number of failures; a per-IP route limiter adds a second layer.
 * - Unknown emails and wrong passwords return the same message, and an unknown
 *   email still performs a hash check to keep response timing uniform.
 * - The session id is regenerated on success (session fixation).
 */
final class AttemptLogin
{
    public function __construct(private readonly AuthEventRecorder $events) {}

    public function handle(Request $request, string $email, string $password): User
    {
        $email = mb_strtolower(trim($email));
        $throttleKey = 'login:'.hash('sha256', $email.'|'.$request->ip());
        $maxAttempts = (int) config('erp.auth.max_login_attempts');

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $this->events->record(AuthEventType::LoginLockedOut, null, $email);

            throw new BusinessRuleViolation(
                "Too many failed login attempts. Try again in {$this->minutes($seconds)}.",
                'TOO_MANY_LOGIN_ATTEMPTS',
                status: 429,
            );
        }

        /** @var User|null $user */
        $user = User::query()->where('email', $email)->first();

        // Constant-ish time: always verify a hash, even for unknown users.
        $passwordValid = Hash::check($password, $user->password ?? $this->dummyHash());

        if ($user === null || ! $passwordValid) {
            RateLimiter::hit($throttleKey, (int) config('erp.auth.lockout_seconds'));
            $this->events->record(AuthEventType::LoginFailed, $user, $email);

            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        if (! $user->isActive()) {
            $this->events->record(AuthEventType::LoginBlockedInactive, $user);

            throw new BusinessRuleViolation(
                'This account has been deactivated. Contact your administrator.',
                'ACCOUNT_INACTIVE',
                status: 403,
            );
        }

        RateLimiter::clear($throttleKey);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        if (Hash::needsRehash($user->password)) {
            $user->password = $password;
        }

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        $this->events->record(AuthEventType::LoginSucceeded, $user);

        return $user;
    }

    private function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make('timing-equaliser');
    }

    private function minutes(int $seconds): string
    {
        $minutes = (int) ceil($seconds / 60);

        return $minutes <= 1 ? '1 minute' : "{$minutes} minutes";
    }
}
