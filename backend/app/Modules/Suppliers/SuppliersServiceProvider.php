<?php

namespace App\Modules\Suppliers;

use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Policies\SupplierPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class SuppliersServiceProvider extends ServiceProvider
{
    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(SupplierPermissions::definitions());

        Gate::policy(Supplier::class, SupplierPolicy::class);
    }
}
