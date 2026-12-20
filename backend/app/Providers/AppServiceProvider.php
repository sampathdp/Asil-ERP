<?php

namespace App\Providers;

use App\Modules\AccessControl\Models\Role;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\CustomerReturns\Models\CustomerCreditNote;
use App\Modules\CustomerReturns\Models\CustomerReturn;
use App\Modules\Customers\Models\Customer;
use App\Modules\Files\Models\FileRecord;
use App\Modules\Identity\Models\User;
use App\Modules\Imports\Models\ImportCostCategory;
use App\Modules\Imports\Models\ImportExchangeRate;
use App\Modules\Imports\Models\ImportLandedCostCalculation;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Models\ImportShipmentCost;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Models\StockReservation;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Models\StockTransferReceipt;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use App\Modules\Pricing\Models\ProductPrice;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\GoodsReceivedNoteLine;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\PurchaseOrderRevision;
use App\Modules\Purchasing\Models\SupplierCreditNote;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Models\SupplierPaymentAllocation;
use App\Modules\Sales\Models\SalesDispatch;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Sales\Models\SalesPick;
use App\Modules\Sales\Models\SalesQuotation;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Shared\Support\RequestContext;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierAccount;
use App\Modules\Suppliers\Models\SupplierBankAccount;
use App\Modules\Suppliers\Models\SupplierContact;
use App\Modules\Suppliers\Models\SupplierDocument;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use App\Modules\Suppliers\Models\SupplierTerms;
use App\Modules\System\Models\DocumentSequence;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PermissionRegistry::class);
        $this->app->scoped(RequestContext::class, fn ($app) => new RequestContext(
            $app->bound('request') ? $app->make('request') : null
        ));
    }

    public function boot(): void
    {
        $proxies = config('erp.trusted_proxies', []);
        if ($proxies !== []) {
            TrustProxies::at($proxies);
        }

        // Catch lazy loading (N+1), silently discarded attributes and missing
        // attributes during development and tests.
        Model::shouldBeStrict(! $this->app->isProduction());

        // Stable type names in polymorphic columns (audit_logs, model_has_roles)
        // instead of PHP class names, so refactoring never breaks stored data.
        Relation::enforceMorphMap([
            'user' => User::class,
            'role' => Role::class,
            'organization' => Organization::class,
            'branch' => Branch::class,
            'file_record' => FileRecord::class,
            'document_sequence' => DocumentSequence::class,
            'audit_log' => AuditLog::class,
            'sales_representative' => SalesRepresentative::class,
            'customer' => Customer::class,
            'product' => Product::class,
            'product_category' => ProductCategory::class,
            'unit_of_measure' => UnitOfMeasure::class,
            'product_price' => ProductPrice::class,
            'warehouse' => Warehouse::class,
            'warehouse_location' => WarehouseLocation::class,
            'opening_stock_batch' => OpeningStockBatch::class,
            'stock_posting' => StockPosting::class,
            'stock_movement' => StockMovement::class,
            'stock_adjustment' => StockAdjustment::class,
            'stock_transfer' => StockTransfer::class,
            'stock_transfer_receipt' => StockTransferReceipt::class,
            'supplier' => Supplier::class,
            'supplier_contact' => SupplierContact::class,
            'supplier_document' => SupplierDocument::class,
            'supplier_terms' => SupplierTerms::class,
            'supplier_bank_account' => SupplierBankAccount::class,
            'supplier_account' => SupplierAccount::class,
            'supplier_ledger_entry' => SupplierLedgerEntry::class,
            'purchase_order' => PurchaseOrder::class,
            'goods_received_note' => GoodsReceivedNote::class,
            'goods_received_note_line' => GoodsReceivedNoteLine::class,
            'purchase_order_line' => PurchaseOrderLine::class,
            'purchase_order_revision' => PurchaseOrderRevision::class,
            'supplier_invoice' => SupplierInvoice::class,
            'supplier_payment' => SupplierPayment::class,
            'supplier_payment_allocation' => SupplierPaymentAllocation::class,
            'supplier_credit_note' => SupplierCreditNote::class,
            'import_shipment' => ImportShipment::class,
            'import_shipment_cost' => ImportShipmentCost::class,
            'import_exchange_rate' => ImportExchangeRate::class,
            'import_cost_category' => ImportCostCategory::class,
            'import_landed_cost_calculation' => ImportLandedCostCalculation::class,
            'sales_order' => SalesOrder::class,
            'sales_order_item' => SalesOrderItem::class,
            'sales_quotation' => SalesQuotation::class,
            'sales_pick' => SalesPick::class,
            'sales_dispatch' => SalesDispatch::class,
            'sales_invoice' => SalesInvoice::class,
            'customer_return' => CustomerReturn::class,
            'customer_credit_note' => CustomerCreditNote::class,
            'stock_reservation' => StockReservation::class,
            'customer_payment' => \App\Modules\AccountsReceivable\Models\CustomerPayment::class,
            'customer_adjustment' => \App\Modules\AccountsReceivable\Models\CustomerAdjustment::class,
            'customer_credit_posting' => \App\Modules\AccountsReceivable\Models\CustomerCreditPosting::class,
            'customer_collection_discrepancy' => \App\Modules\AccountsReceivable\Models\CollectionDiscrepancy::class,
        ]);

        // Destructive schema commands are disabled in production.
        DB::prohibitDestructiveCommands($this->app->isProduction());

        $this->configureRateLimiting();

        Gate::define('viewApiDocs', fn (?User $user = null) => $this->app->environment('local')
            || ($user !== null && $user->isSuperAdmin()));
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)
            ->by($request->user()?->getAuthIdentifier() ?: $request->ip()));

        // Public auth endpoints: per IP, on top of the per-account lockout in AttemptLogin.
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(20)
            ->by($request->user()?->getAuthIdentifier() ?: $request->ip()));
    }
}
