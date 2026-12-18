<?php

namespace App\Modules\AccessControl;

use App\Modules\AccessControl\Console\SyncPermissionsCommand;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AccessControlServiceProvider extends ServiceProvider
{
    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(AccessControlPermissions::definitions());

        // A Super Admin holds every catalogue permission. This only short-circuits
        // plain permission checks: policy abilities (view/update a record) still
        // run, so record-level scope rules apply to Super Admins too.
        Gate::before(function (mixed $user, string $ability) use ($permissions): ?bool {
            if ($user instanceof OrganizationMember && $permissions->has($ability) && $user->isSuperAdmin()) {
                return true;
            }

            return null;
        });

        if ($this->app->runningInConsole()) {
            $this->commands([SyncPermissionsCommand::class]);
        }
    }
}
