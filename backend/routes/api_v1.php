<?php

use App\Http\Controllers\Api\V1\DashboardController;
use App\Modules\Identity\IdentityPermissions;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1  (prefix: /api/v1, route names: api.v1.*)
|--------------------------------------------------------------------------
|
| Each module owns its routes. Protected routes use the "authenticated"
| middleware group (auth:sanctum + active + password.changed + throttle:api)
| and a permission check ("can:<permission>") or a policy in the controller.
|
*/

require app_path('Modules/System/Http/routes.php');
require app_path('Modules/Identity/Http/routes.php');
require app_path('Modules/AccessControl/Http/routes.php');
require app_path('Modules/Organization/Http/routes.php');
require app_path('Modules/Audit/Http/routes.php');
require app_path('Modules/Files/Http/routes.php');
require app_path('Modules/SalesRepresentatives/Http/routes.php');
require app_path('Modules/Customers/Http/routes.php');
require app_path('Modules/Products/Http/routes.php');
require app_path('Modules/Pricing/Http/routes.php');
require app_path('Modules/Warehouses/Http/routes.php');
require app_path('Modules/Inventory/Http/routes.php');
require app_path('Modules/Suppliers/Http/routes.php');
require app_path('Modules/Purchasing/Http/routes.php');
require app_path('Modules/Imports/Http/routes.php');
require app_path('Modules/Sales/Http/routes.php');
require app_path('Modules/CustomerReturns/Http/routes.php');
require app_path('Modules/AccountsReceivable/Http/routes.php');

Route::middleware('authenticated')->group(function (): void {
    Route::get('dashboard/summary', [DashboardController::class, 'summary'])
        ->middleware('can:'.IdentityPermissions::DASHBOARD_VIEW)->name('dashboard.summary');
});
