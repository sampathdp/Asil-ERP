<?php

namespace App\Modules\Imports;

use App\Modules\Imports\Models\ImportExchangeRate;
use App\Modules\Imports\Models\ImportLandedCostCalculation;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Policies\ExchangeRatePolicy;
use App\Modules\Imports\Policies\LandedCostPolicy;
use App\Modules\Imports\Policies\ShipmentPolicy;
use App\Modules\Imports\Services\ShipmentExchangeRates;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Shared\Contracts\ReceiptExchangeRates;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class ImportsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ReceiptExchangeRates::class, ShipmentExchangeRates::class);
    }

    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(ImportPermissions::definitions());

        Gate::policy(ImportShipment::class, ShipmentPolicy::class);
        Gate::policy(ImportExchangeRate::class, ExchangeRatePolicy::class);
        Gate::policy(ImportLandedCostCalculation::class, LandedCostPolicy::class);
    }
}
