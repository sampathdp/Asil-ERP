<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Console\CreateSuperAdminCommand;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Policies\UserPolicy;
use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class IdentityServiceProvider extends ServiceProvider
{
    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(IdentityPermissions::definitions());

        Gate::policy(User::class, UserPolicy::class);

        if ($this->app->runningInConsole()) {
            $this->commands([CreateSuperAdminCommand::class]);
        }

        // Password policy for every password set in the application.
        Password::defaults(function () {
            $rule = Password::min(12)->letters()->mixedCase()->numbers()->max(128);

            // Breached-password check (k-anonymity API) only where outbound HTTPS is expected.
            return $this->app->isProduction() ? $rule->uncompromised() : $rule;
        });

        // Reset links point at the SPA, which posts the token back to the API.
        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            return rtrim((string) config('erp.frontend_url'), '/')
                .'/reset-password?token='.urlencode($token)
                .'&email='.urlencode($user->email);
        });
    }
}
