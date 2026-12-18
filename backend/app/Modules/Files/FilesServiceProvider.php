<?php

namespace App\Modules\Files;

use App\Modules\Files\Models\FileRecord;
use App\Modules\Files\Policies\FileRecordPolicy;
use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class FilesServiceProvider extends ServiceProvider
{
    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(FilePermissions::definitions());

        Gate::policy(FileRecord::class, FileRecordPolicy::class);
    }
}
