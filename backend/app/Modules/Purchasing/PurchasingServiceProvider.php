<?php

namespace App\Modules\Purchasing;

use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\SupplierCreditNote;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Policies\GoodsReceiptPolicy;
use App\Modules\Purchasing\Policies\PurchaseOrderPolicy;
use App\Modules\Purchasing\Policies\SupplierCreditNotePolicy;
use App\Modules\Purchasing\Policies\SupplierInvoicePolicy;
use App\Modules\Purchasing\Policies\SupplierPaymentPolicy;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Shared\Contracts\ReceiptExchangeRates;
use App\Modules\Shared\Support\NoReceiptExchangeRates;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class PurchasingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Imports replaces this binding with the shipment-based implementation.
        $this->app->bindIf(ReceiptExchangeRates::class, NoReceiptExchangeRates::class);
    }

    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(PurchasingPermissions::definitions());

        Gate::policy(PurchaseOrder::class, PurchaseOrderPolicy::class);
        Gate::policy(GoodsReceivedNote::class, GoodsReceiptPolicy::class);
        Gate::policy(SupplierInvoice::class, SupplierInvoicePolicy::class);
        Gate::policy(SupplierPayment::class, SupplierPaymentPolicy::class);
        Gate::policy(SupplierCreditNote::class, SupplierCreditNotePolicy::class);
    }
}
