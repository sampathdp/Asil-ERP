<?php

namespace App\Modules\SalesRepresentatives;

use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\SalesRepresentatives\Policies\SalesRepresentativePolicy;
use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class SalesRepresentativesServiceProvider extends ServiceProvider
{
    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(SalesRepresentativePermissions::definitions());

        Gate::policy(SalesRepresentative::class, SalesRepresentativePolicy::class);
    }
}
