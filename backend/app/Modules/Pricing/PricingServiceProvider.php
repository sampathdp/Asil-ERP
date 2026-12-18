<?php

namespace App\Modules\Pricing;

use App\Modules\Pricing\Policies\ProductPricingGate;
use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class PricingServiceProvider extends ServiceProvider
{
    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(PricingPermissions::definitions());

        Gate::define('viewPrices', [ProductPricingGate::class, 'view']);
        Gate::define('updatePrices', [ProductPricingGate::class, 'update']);
    }
}
