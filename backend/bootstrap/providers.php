<?php

use App\Modules\AccessControl\AccessControlServiceProvider;
use App\Modules\AccountsReceivable\AccountsReceivableServiceProvider;
use App\Modules\Audit\AuditServiceProvider;
use App\Modules\CustomerReturns\CustomerReturnsServiceProvider;
use App\Modules\Customers\CustomersServiceProvider;
use App\Modules\Files\FilesServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Imports\ImportsServiceProvider;
use App\Modules\Inventory\InventoryServiceProvider;
use App\Modules\Organization\OrganizationServiceProvider;
use App\Modules\Pricing\PricingServiceProvider;
use App\Modules\Products\ProductsServiceProvider;
use App\Modules\Purchasing\PurchasingServiceProvider;
use App\Modules\Sales\SalesServiceProvider;
use App\Modules\SalesRepresentatives\SalesRepresentativesServiceProvider;
use App\Modules\Suppliers\SuppliersServiceProvider;
use App\Modules\System\SystemServiceProvider;
use App\Modules\Warehouses\WarehousesServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    // Modules (each registers its permissions, policies and commands).
    AuditServiceProvider::class,
    OrganizationServiceProvider::class,
    AccessControlServiceProvider::class,
    IdentityServiceProvider::class,
    SystemServiceProvider::class,
    FilesServiceProvider::class,
    // Stage 1: master data.
    SalesRepresentativesServiceProvider::class,
    CustomersServiceProvider::class,
    ProductsServiceProvider::class,
    PricingServiceProvider::class,
    WarehousesServiceProvider::class,
    // Stage 2.1: inventory engine (after Products and Warehouses: replaces their stock guards).
    InventoryServiceProvider::class,
    // Stage 2.2: supplier management (foundation for purchasing and imports).
    SuppliersServiceProvider::class,
    // Stage 2.3: purchasing (orders, receipts, supplier invoices, payments, credit notes).
    PurchasingServiceProvider::class,
    // Stage 2.4: import management and landed cost (after Purchasing: replaces its receipt exchange-rate binding).
    ImportsServiceProvider::class,
    // Stage 2.6: sales orders, reservations, dispatch and invoicing.
    SalesServiceProvider::class,
    CustomerReturnsServiceProvider::class,
    // Stage 2.8: accounts receivable (after Sales: replaces its CustomerReceivables binding).
    AccountsReceivableServiceProvider::class,
];
