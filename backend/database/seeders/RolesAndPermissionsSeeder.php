<?php

namespace Database\Seeders;

use App\Modules\AccessControl\AccessControlPermissions as AC;
use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Services\PermissionSynchronizer;
use App\Modules\Audit\AuditPermissions as AU;
use App\Modules\Customers\CustomerPermissions as CUS;
use App\Modules\Files\FilePermissions as F;
use App\Modules\Identity\IdentityPermissions as ID;
use App\Modules\Inventory\InventoryPermissions as INV;
use App\Modules\Organization\OrganizationPermissions as ORG;
use App\Modules\Pricing\PricingPermissions as PRC;
use App\Modules\Products\ProductPermissions as PRD;
use App\Modules\SalesRepresentatives\SalesRepresentativePermissions as REP;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Suppliers\SupplierPermissions as SUP;
use App\Modules\Warehouses\WarehousePermissions as WH;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

/**
 * Synchronises the permission catalogue and creates the system roles.
 *
 * Default permission sets are applied only when a role is first created, so
 * permissions customised later by administrators are preserved on re-runs.
 * Super Admin needs no stored permissions (it is granted everything by
 * Gate::before); Admin is kept in sync with the full catalogue.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * @return array<string, list<string>>
     */
    public static function defaultPermissions(): array
    {
        $all = app(PermissionRegistry::class)->names();

        return [
            SystemRole::SuperAdmin->value => [],
            SystemRole::Admin->value => $all,
            SystemRole::Manager->value => [
                ID::DASHBOARD_VIEW, ID::USERS_VIEW,
                ORG::ORGANIZATION_VIEW, ORG::BRANCHES_VIEW, ORG::SETTINGS_VIEW,
                AC::ROLES_VIEW, AU::VIEW,
                F::UPLOAD, F::VIEW, F::VIEW_SENSITIVE,
                REP::VIEW, CUS::VIEW, PRD::VIEW, PRC::VIEW, WH::VIEW,
                INV::VIEW, INV::VIEW_LEDGER, INV::VIEW_COSTS, INV::VIEW_REPORTS, INV::ADJUSTMENTS_VIEW, INV::TRANSFERS_VIEW,
                // Read-only supplier access; approvals, terms, bank details and accounts are assigned explicitly by an administrator.
                SUP::VIEW, SUP::VIEW_CONTACTS, SUP::VIEW_REPORTS,
            ],
            SystemRole::Cashier->value => [ID::DASHBOARD_VIEW, F::UPLOAD, F::VIEW, CUS::VIEW, PRD::VIEW, PRC::VIEW, INV::VIEW],
            SystemRole::SalesRepresentative->value => [ID::DASHBOARD_VIEW, F::UPLOAD, PRD::VIEW, PRC::VIEW, INV::VIEW],
            SystemRole::BusinessPartner->value => [ID::DASHBOARD_VIEW],
        ];
    }

    public function run(PermissionSynchronizer $synchronizer): void
    {
        $synchronizer->sync();
        $defaults = self::defaultPermissions();

        foreach (SystemRole::cases() as $systemRole) {
            /** @var Role $role */
            $role = Role::query()->firstOrNew(['name' => $systemRole->value, 'guard_name' => Role::GUARD]);
            $isNew = ! $role->exists;

            $role->fill([
                'display_name' => $systemRole->displayName(),
                'description' => $role->description ?? $systemRole->description(),
                'is_system' => true,
            ])->save();

            if ($isNew || $systemRole === SystemRole::Admin) {
                $role->syncPermissions($defaults[$systemRole->value]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
