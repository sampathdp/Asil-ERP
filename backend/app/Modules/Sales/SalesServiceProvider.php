<?php

namespace App\Modules\Sales;

use App\Modules\Sales\Models\SalesDispatch;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesPick;
use App\Modules\Sales\Models\SalesQuotation;
use App\Modules\Sales\Policies\SalesDispatchPolicy;
use App\Modules\Sales\Policies\SalesInvoicePolicy;
use App\Modules\Sales\Policies\SalesOrderPolicy;
use App\Modules\Sales\Policies\SalesPickPolicy;
use App\Modules\Sales\Policies\SalesQuotationPolicy;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Shared\Contracts\CustomerReceivables;
use App\Modules\Shared\Support\NoCustomerReceivables;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class SalesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Stage 2.8 (Accounts Receivable) replaces this binding.
        $this->app->bindIf(CustomerReceivables::class, NoCustomerReceivables::class);
    }

    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(SalesPermissions::definitions());
        Gate::policy(SalesOrder::class, SalesOrderPolicy::class);
        Gate::policy(SalesQuotation::class, SalesQuotationPolicy::class);
        Gate::policy(SalesPick::class, SalesPickPolicy::class);
        Gate::policy(SalesDispatch::class, SalesDispatchPolicy::class);
        Gate::policy(SalesInvoice::class, SalesInvoicePolicy::class);
    }
}
