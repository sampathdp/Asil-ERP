<?php

namespace App\Modules\Sales\Services;

use App\Modules\Customers\Models\Customer;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Database\Eloquent\Builder;

/**
 * Representative / customer access. Users with sales_orders.view_all see every
 * customer; everyone else sees only customers assigned to the representative
 * record linked to their login (none if they are not a representative).
 */
final class SalesScope
{
    public static function seesAll(OrganizationMember $user): bool
    {
        return $user->can(P::ORDERS_VIEW_ALL);
    }

    /** @return list<int> */
    public static function representativeIds(OrganizationMember $user): array
    {
        return SalesRepresentative::query()
            ->where('organization_id', $user->organizationId())
            ->where('user_id', $user->getAuthIdentifier())
            ->pluck('id')->all();
    }

    /**
     * Restrict a customer query to what the user may serve.
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public static function customers(OrganizationMember $user, Builder $query): Builder
    {
        $query->where('organization_id', $user->organizationId());
        if (self::seesAll($user)) {
            return $query;
        }
        $reps = self::representativeIds($user);

        return $reps === [] ? $query->whereRaw('1 = 0') : $query->whereIn('sales_representative_id', $reps);
    }

    /**
     * Restrict a sales-document query (columns customer_id, sales_representative_id, created_by).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function documents(OrganizationMember $user, Builder $query): Builder
    {
        $query->where('organization_id', $user->organizationId());
        if (self::seesAll($user)) {
            return $query;
        }
        $reps = self::representativeIds($user);

        return $query->where(function (Builder $q) use ($reps, $user): void {
            $q->where('created_by', $user->getAuthIdentifier());
            if ($reps !== []) {
                $q->orWhereIn('sales_representative_id', $reps);
            }
        });
    }

    public static function coversDocument(OrganizationMember $user, int $organizationId, ?int $representativeId, ?int $createdBy): bool
    {
        if ($organizationId !== $user->organizationId()) {
            return false;
        }

        return self::seesAll($user)
            || $createdBy === (int) $user->getAuthIdentifier()
            || ($representativeId !== null && in_array($representativeId, self::representativeIds($user), true));
    }
}
