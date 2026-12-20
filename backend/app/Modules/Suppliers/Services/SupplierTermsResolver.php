<?php

namespace App\Modules\Suppliers\Services;

use App\Modules\Organization\Models\Organization;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierTerms;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * "Which commercial terms applied to this supplier on date X". Purchasing
 * calls current() when it creates or confirms a document and stores the
 * returned row's id on the document, so later changes never reach back.
 */
final class SupplierTermsResolver
{
    /**
     * Today's date in the organisation's time zone (business date).
     */
    public function businessDate(int $organizationId): string
    {
        $timezone = (string) Organization::query()->whereKey($organizationId)->value('timezone');

        return Carbon::now($timezone)->toDateString();
    }

    public function current(Supplier $supplier, ?CarbonInterface $date = null): ?SupplierTerms
    {
        return SupplierTerms::query()
            ->where('supplier_id', $supplier->id)
            ->where('effective_from', '<=', $date?->toDateString() ?? $this->businessDate($supplier->organization_id))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The row in force for each of several suppliers (list screens), keyed by supplier id.
     *
     * @param  list<int>  $supplierIds
     * @return array<int, SupplierTerms>
     */
    public function currentFor(array $supplierIds, string $date): array
    {
        if ($supplierIds === []) {
            return [];
        }

        /** @var Collection<int, SupplierTerms> $rows */
        $rows = SupplierTerms::query()
            ->whereIn('supplier_id', $supplierIds)
            ->where('effective_from', '<=', $date)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get();

        $current = [];
        foreach ($rows as $row) {
            $current[$row->supplier_id] ??= $row;
        }

        return $current;
    }

    /**
     * Versions that start after today.
     *
     * @return Collection<int, SupplierTerms>
     */
    public function scheduled(Supplier $supplier): Collection
    {
        return SupplierTerms::query()
            ->where('supplier_id', $supplier->id)
            ->where('effective_from', '>', $this->businessDate($supplier->organization_id))
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get();
    }
}
