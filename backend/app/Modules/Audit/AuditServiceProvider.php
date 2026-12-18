<?php

namespace App\Modules\Audit;

use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Support\ServiceProvider;

class AuditServiceProvider extends ServiceProvider
{
    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(AuditPermissions::definitions());
    }
}
