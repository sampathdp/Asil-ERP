<?php

namespace App\Providers;

use App\Modules\AccessControl\Models\Role;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Models\Customer;
use App\Modules\Files\Models\FileRecord;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Models\StockTransferReceipt;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use App\Modules\Pricing\Models\ProductPrice;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Shared\Support\RequestContext;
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
