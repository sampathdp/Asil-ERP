<?php

namespace App\Modules\AccountsReceivable;

use App\Modules\AccountsReceivable\Contracts\ReceivablesJournal;
use App\Modules\AccountsReceivable\Services\CustomerReceivablesService;
use App\Modules\AccountsReceivable\Support\NullReceivablesJournal;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Shared\Contracts\CustomerReceivables;
use Illuminate\Support\ServiceProvider;

class AccountsReceivableServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Replaces Sales' NoCustomerReceivables: the credit check now sees real receivables.
        $this->app->bind(CustomerReceivables::class, CustomerReceivablesService::class);
        // No general ledger exists yet (ADR-060): a future GL module rebinds this.
        $this->app->bindIf(ReceivablesJournal::class, NullReceivablesJournal::class);
    }

    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(AccountsReceivablePermissions::definitions());
    }
}
