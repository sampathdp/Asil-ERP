<?php

use App\Modules\AccessControl\AccessControlServiceProvider;
use App\Modules\Audit\AuditServiceProvider;
use App\Modules\Customers\CustomersServiceProvider;
use App\Modules\Files\FilesServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Inventory\InventoryServiceProvider;
use App\Modules\Organization\OrganizationServiceProvider;
use App\Modules\Pricing\PricingServiceProvider;
use App\Modules\Products\ProductsServiceProvider;
use App\Modules\SalesRepresentatives\SalesRepresentativesServiceProvider;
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
];
