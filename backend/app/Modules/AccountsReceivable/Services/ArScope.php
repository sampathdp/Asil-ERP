<?php

namespace App\Modules\AccountsReceivable\Services;

use App\Modules\AccountsReceivable\AccountsReceivablePermissions as P;
use App\Modules\Customers\Models\Customer;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Organisation, branch and customer access for receivables. A user bound to a
 * branch sees that branch's rows; without receivables.view_all only customers
 * assigned to the user's own representative record (or documents the user
 * created) are visible. Out-of-scope records are "not found".
 */
final class ArScope
{
    public static function seesAll(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW_ALL);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function documents(OrganizationMember $user, Builder $query, bool $hasCreator = false, string $customerColumn = 'customer_id', string $branchColumn = 'branch_id'): Builder
    {
        $query->where($query->getModel()->getTable().'.organization_id', $user->organizationId());
        if ($user->branchId() !== null && $branchColumn !== '' && Schema::hasColumn($query->getModel()->getTable(), $branchColumn)) {
            $query->where($query->getModel()->getTable().'.'.$branchColumn, $user->branchId());
        }
        if (self::seesAll($user)) {
            return $query;
        }
        $reps = SalesScope::representativeIds($user);
        $table = $query->getModel()->getTable();

        return $query->where(function (Builder $q) use ($reps, $user, $hasCreator, $customerColumn, $table): void {
            if ($reps !== []) {
                $q->whereIn("{$table}.{$customerColumn}", Customer::query()->select('id')->whereIn('sales_representative_id', $reps));
            } else {
                $q->whereRaw('1 = 0');
            }
            if ($hasCreator) {
                $q->orWhere("{$table}.created_by", $user->getAuthIdentifier());
            }
        });
    }

    /** @return Builder<Customer> */
    public static function customers(OrganizationMember $user): Builder
    {
        $query = Customer::query()->where('organization_id', $user->organizationId());
        if (self::seesAll($user)) {
            return $query;
        }
        $reps = SalesScope::representativeIds($user);

        return $reps === [] ? $query->whereRaw('1 = 0') : $query->whereIn('sales_representative_id', $reps);
    }

    public static function coversCustomer(OrganizationMember $user, Customer $customer): bool
    {
        return self::customers($user)->whereKey($customer->id)->exists();
    }

    /** 404 unless the row is inside the user's scope. */
    public static function assertCovers(OrganizationMember $user, Model $row, bool $hasCreator = false): void
    {
        $inScope = self::documents($user, $row::query(), $hasCreator)->whereKey($row->getKey())->exists();
        abort_unless($inScope, 404);
    }
}
