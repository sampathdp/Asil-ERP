<?php

namespace App\Modules\AccessControl\Services;

use App\Modules\AccessControl\Models\Permission;
use App\Modules\AccessControl\Models\Role;
use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Makes the permissions table match the code-level catalogue. Safe to run on
 * every deployment.
 */
final class PermissionSynchronizer
{
    public function __construct(
        private readonly PermissionRegistry $registry,
        private readonly PermissionRegistrar $registrar,
    ) {}

    /**
     * @return array{created: list<string>, removed: list<string>}
     */
    public function sync(bool $removeStale = false): array
    {
        $guard = Role::GUARD;
        $catalogue = $this->registry->names();

        $result = DB::transaction(function () use ($guard, $catalogue, $removeStale): array {
            $existing = Permission::query()->where('guard_name', $guard)->pluck('name')->all();

            $created = array_values(array_diff($catalogue, $existing));
            foreach ($created as $name) {
                Permission::query()->create(['name' => $name, 'guard_name' => $guard]);
            }

            $stale = array_values(array_diff($existing, $catalogue));
            if ($removeStale && $stale !== []) {
                Permission::query()->where('guard_name', $guard)->whereIn('name', $stale)->delete();
            }

            return ['created' => $created, 'removed' => $removeStale ? $stale : []];
        });

        $this->registrar->forgetCachedPermissions();

        return $result;
    }
}
