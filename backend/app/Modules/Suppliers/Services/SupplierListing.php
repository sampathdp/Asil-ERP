<?php

namespace App\Modules\Suppliers\Services;

use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Suppliers\Enums\PaymentTermsType;
use App\Modules\Suppliers\Enums\SupplierStatus;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\SupplierPermissions;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The one definition of how suppliers are searched, filtered and sorted. The
 * list endpoint and every report build their query here, so a report's totals
 * and the rows it shows always match the same filters (ADR-035).
 *
 * Filters that look at commercial terms (currency, payment terms, credit)
 * require suppliers.view_terms, because they would otherwise reveal terms the
 * user may not see.
 */
final class SupplierListing
{
    public function __construct(private readonly SupplierTermsResolver $terms) {}

    /**
     * @return ListQuery<Supplier>
     */
    public function for(Request $request, OrganizationMember $user, Organization $organization): ListQuery
    {
        $today = $this->terms->businessDate($organization->id);
        $mayViewTerms = $user->can(SupplierPermissions::VIEW_TERMS);

        $currentTerms = function (string $column, Closure $apply) use ($mayViewTerms, $today): Closure {
            return function (Builder $query, string $value) use ($column, $apply, $mayViewTerms, $today): void {
                if (! $mayViewTerms) {
                    throw new AuthorizationException('Filtering by commercial terms requires permission to view supplier terms.');
                }
                $this->whereCurrentTerms($query, $today, fn ($terms) => $apply($terms, $column, $value));
            };
        };

        return ListQuery::for(
            Supplier::query()->where('suppliers.organization_id', $organization->id),
            $request,
        )
            ->searchable(['suppliers.code', 'suppliers.name', 'suppliers.business_registration_number', 'suppliers.contact_person', 'suppliers.email', 'suppliers.phone'])
            ->filters([
                'code' => fn (Builder $q, string $v) => $q->where('suppliers.code', 'like', ListQuery::likeEscape($v).'%'),
                'name' => fn (Builder $q, string $v) => $q->where('suppliers.name', 'like', '%'.ListQuery::likeEscape($v).'%'),
                'supplier_type' => 'suppliers.supplier_type',
                'country_code' => fn (Builder $q, string $v) => $q->where('suppliers.country_code', strtoupper($v)),
                'city' => fn (Builder $q, string $v) => $q->where('suppliers.city', 'like', '%'.ListQuery::likeEscape($v).'%'),
                'status' => 'suppliers.status',
                // Active / inactive in the sense of "usable now" (the lifecycle status stays the source of truth).
                'is_active' => fn (Builder $q, string $v) => $q->where('suppliers.status', filter_var($v, FILTER_VALIDATE_BOOL) ? SupplierStatus::Active : SupplierStatus::Inactive),
                'registration_number' => fn (Builder $q, string $v) => $q->where('suppliers.business_registration_number', 'like', '%'.ListQuery::likeEscape($v).'%'),
                'locality' => fn (Builder $q, string $v) => match ($v) {
                    'local' => $q->where('suppliers.country_code', $organization->country_code),
                    'foreign' => $q->where('suppliers.country_code', '!=', $organization->country_code),
                    default => $q,
                },
                'currency' => $currentTerms('currency_code', fn ($terms, $c, $v) => $terms->where($c, strtoupper($v))),
                'payment_terms' => $currentTerms('payment_terms_type', fn ($terms, $c, $v) => $terms->where($c, $v)),
                'credit' => $currentTerms('payment_terms_type', fn ($terms, $c, $v) => filter_var($v, FILTER_VALIDATE_BOOL)
                    ? $terms->where($c, PaymentTermsType::Credit)
                    : $terms->where($c, '!=', PaymentTermsType::Credit)),
                'created_from' => fn (Builder $q, string $v) => $q->where('suppliers.created_at', '>=', $v.' 00:00:00'),
                'created_to' => fn (Builder $q, string $v) => $q->where('suppliers.created_at', '<=', $v.' 23:59:59'),
                'updated_from' => fn (Builder $q, string $v) => $q->where('suppliers.updated_at', '>=', $v.' 00:00:00'),
                'updated_to' => fn (Builder $q, string $v) => $q->where('suppliers.updated_at', '<=', $v.' 23:59:59'),
            ])
            ->sorts([
                'name' => 'suppliers.name',
                'code' => 'suppliers.code',
                'supplier_type' => 'suppliers.supplier_type',
                'country_code' => 'suppliers.country_code',
                'status' => 'suppliers.status',
                'created_at' => 'suppliers.created_at',
                'updated_at' => 'suppliers.updated_at',
            ], ['name']);
    }

    /**
     * Restricts a supplier query to rows whose terms IN FORCE today satisfy a condition.
     *
     * @param  Builder<Supplier>  $query
     * @param  Closure(\Illuminate\Database\Query\Builder): mixed  $condition
     */
    public function whereCurrentTerms(Builder $query, string $date, Closure $condition): void
    {
        $query->whereExists(function ($exists) use ($date, $condition): void {
            $exists->select(DB::raw(1))
                ->from('supplier_terms as st')
                ->whereColumn('st.supplier_id', 'suppliers.id')
                ->whereRaw('st.id = (select st2.id from supplier_terms as st2 where st2.supplier_id = suppliers.id and st2.effective_from <= ? order by st2.effective_from desc, st2.id desc limit 1)', [$date]);
            $condition($exists);
        });
    }
}
