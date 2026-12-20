<?php

namespace App\Modules\Suppliers\Services;

use App\Modules\Organization\Models\Organization;
use App\Modules\Suppliers\Enums\PaymentTermsType;
use App\Modules\Suppliers\Enums\SupplierStatus;
use App\Modules\Suppliers\Enums\SupplierType;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;

/**
 * Counts over a supplier query that already carries the caller's filters
 * (SupplierListing), so every report agrees with the list. No monetary totals
 * are produced here.
 */
final class SupplierReports
{
    public function __construct(
        private readonly SupplierListing $listing,
        private readonly SupplierTermsResolver $terms,
    ) {}

    /**
     * @param  Builder<Supplier>  $constrained
     * @return array<string, int>
     */
    public function byStatus(Builder $constrained): array
    {
        /** @var array<string, int|string> $counts */
        $counts = (clone $constrained)->reorder()->selectRaw('suppliers.status as k, count(*) as c')->groupBy('suppliers.status')->pluck('c', 'k')->all();

        $result = [];
        foreach (SupplierStatus::cases() as $status) {
            $result[$status->value] = (int) ($counts[$status->value] ?? 0);
        }

        return $result;
    }

    /**
     * @param  Builder<Supplier>  $constrained
     * @return array<string, int>
     */
    public function byType(Builder $constrained): array
    {
        /** @var array<string, int|string> $counts */
        $counts = (clone $constrained)->reorder()->selectRaw('suppliers.supplier_type as k, count(*) as c')->groupBy('suppliers.supplier_type')->pluck('c', 'k')->all();

        $result = [];
        foreach (SupplierType::cases() as $type) {
            $result[$type->value] = (int) ($counts[$type->value] ?? 0);
        }

        return $result;
    }

    /**
     * @param  Builder<Supplier>  $constrained
     * @return list<array{country_code: string, total: int}>
     */
    public function byCountry(Builder $constrained): array
    {
        return (clone $constrained)->reorder()
            ->selectRaw('suppliers.country_code as country_code, count(*) as total')
            ->groupBy('suppliers.country_code')
            ->orderByDesc('total')->orderBy('country_code')
            ->get()
            ->map(fn ($row) => ['country_code' => (string) $row->getAttribute('country_code'), 'total' => (int) $row->getAttribute('total')])
            ->all();
    }

    /**
     * Type x country matrix with how many of each are active.
     *
     * @param  Builder<Supplier>  $constrained
     * @return list<array{supplier_type: string, country_code: string, total: int, active: int}>
     */
    public function typeByCountry(Builder $constrained): array
    {
        return (clone $constrained)->reorder()
            ->selectRaw("suppliers.supplier_type as type_key, suppliers.country_code as country_key, count(*) as total, sum(case when suppliers.status = 'active' then 1 else 0 end) as active")
            ->groupBy('suppliers.supplier_type', 'suppliers.country_code')
            ->orderBy('suppliers.supplier_type')->orderBy('suppliers.country_code')
            ->get()
            ->map(fn ($row) => [
                'supplier_type' => (string) $row->getAttribute('type_key'),
                'country_code' => (string) $row->getAttribute('country_key'),
                'total' => (int) $row->getAttribute('total'),
                'active' => (int) $row->getAttribute('active'),
            ])
            ->all();
    }

    /**
     * Suppliers whose terms in force today are credit terms.
     *
     * @param  Builder<Supplier>  $constrained
     */
    public function creditSuppliers(Builder $constrained, Organization $organization): int
    {
        $query = (clone $constrained)->reorder();
        $this->listing->whereCurrentTerms($query, $this->terms->businessDate($organization->id), fn ($terms) => $terms->where('st.payment_terms_type', PaymentTermsType::Credit));

        return $query->count();
    }

    /**
     * Local = same country as the organisation.
     *
     * @param  Builder<Supplier>  $constrained
     * @return array{local: int, foreign: int}
     */
    public function locality(Builder $constrained, Organization $organization): array
    {
        $row = (clone $constrained)->reorder()
            ->selectRaw('sum(case when suppliers.country_code = ? then 1 else 0 end) as local_count, count(*) as total', [$organization->country_code])
            ->first();

        $total = (int) ($row?->getAttribute('total') ?? 0);
        $local = (int) ($row?->getAttribute('local_count') ?? 0);

        return ['local' => $local, 'foreign' => $total - $local];
    }

    /**
     * @param  Builder<Supplier>  $constrained
     * @return array<string, mixed>
     */
    public function summary(Builder $constrained, Organization $organization, bool $withCredit): array
    {
        $status = $this->byStatus($constrained);

        return [
            'total' => array_sum($status),
            'by_status' => $status,
            'active' => $status[SupplierStatus::Active->value],
            'inactive' => $status[SupplierStatus::Inactive->value],
            'pending_approval' => $status[SupplierStatus::PendingApproval->value],
            'rejected' => $status[SupplierStatus::Rejected->value],
            ...$this->locality($constrained, $organization),
            'by_type' => $this->byType($constrained),
            'credit_suppliers' => $withCredit ? $this->creditSuppliers($constrained, $organization) : null,
        ];
    }
}
