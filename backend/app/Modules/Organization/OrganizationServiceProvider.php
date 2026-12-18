<?php

namespace App\Modules\Organization;

use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Policies\BranchPolicy;
use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class OrganizationServiceProvider extends ServiceProvider
{
    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(OrganizationPermissions::definitions());

        Gate::policy(Branch::class, BranchPolicy::class);
    }
}
