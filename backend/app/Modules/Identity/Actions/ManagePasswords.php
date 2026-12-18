<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Enums\AuthEventType;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AuthEventRecorder;
use App\Modules\Identity\Services\SessionManager;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Password reset (forgot password) and password change.
 * Any password change signs the user out of every other session.
 */
final class ManagePasswords
{
    public function __construct(
        private readonly AuthEventRecorder $events,
        private readonly SessionManager $sessions,
    ) {}

    /**
     * Always succeeds from the caller's point of view so the endpoint cannot be
     * used to discover which emails have accounts. Inactive accounts get no email.
     */
    public function requestReset(string $email): void
    {
        $email = mb_strtolower(trim($email));

        /** @var User|null $user */
        $user = User::query()->where('email', $email)->first();
        $this->events->record(AuthEventType::PasswordResetRequested, $user, $email);

        if ($user === null || ! $user->isActive()) {
            return;
        }

        $this->broker()->sendResetLink(['email' => $email], function (User $user, string $token): void {
            $user->sendPasswordResetNotification($token);
        });
    }

    public function reset(string $email, string $token, string $password): void
    {
        $status = $this->broker()->reset(
            ['email' => mb_strtolower(trim($email)), 'token' => $token, 'password' => $password],
            function (User $user, string $password): void {
                if (! $user->isActive()) {
                    throw ValidationException::withMessages(['email' => __('passwords.user')]);
                }

                DB::transaction(function () use ($user, $password): void {
                    $this->applyNewPassword($user, $password);
                    $this->sessions->revokeAll($user);
                });

                $this->events->record(AuthEventType::PasswordResetCompleted, $user);
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => __($status)]);
        }
    }

    public function change(User $user, string $newPassword, ?string $currentSessionId): void
    {
        DB::transaction(function () use ($user, $newPassword, $currentSessionId): void {
            $this->applyNewPassword($user, $newPassword);
            $this->sessions->revokeAll($user, $currentSessionId);
        });

        $this->events->record(AuthEventType::PasswordChanged, $user);
    }

    private function applyNewPassword(User $user, string $password): void
    {
        $user->forceFill([
            'password' => $password,
            'must_change_password' => false,
            'password_changed_at' => now(),
            'remember_token' => Str::random(60),
        ])->save();
    }

    private function broker(): PasswordBroker
    {
        /** @var PasswordBroker $broker */
        $broker = Password::broker();

        return $broker;
    }
}
