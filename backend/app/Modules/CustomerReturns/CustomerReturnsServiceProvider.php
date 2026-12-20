<?php

namespace App\Modules\CustomerReturns;

use App\Modules\CustomerReturns\Models\CustomerCreditNote;
use App\Modules\CustomerReturns\Models\CustomerReturn;
use App\Modules\CustomerReturns\Policies\CustomerCreditNotePolicy;
use App\Modules\CustomerReturns\Policies\CustomerReturnPolicy;
use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class CustomerReturnsServiceProvider extends ServiceProvider
{
    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(CustomerReturnsPermissions::definitions());
        Gate::policy(CustomerReturn::class, CustomerReturnPolicy::class);
        Gate::policy(CustomerCreditNote::class, CustomerCreditNotePolicy::class);
    }
}
