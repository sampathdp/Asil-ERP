<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Turns public ids from requests into scoped records, and provides the list
 * filters shared by the inventory endpoints.
 */
trait ResolvesInventoryRecords
{
    protected function warehouseInScope(OrganizationMember $user, string $ulid, string $field): Warehouse
    {
        $warehouse = Warehouse::query()
            ->where('organization_id', $user->organizationId())
            ->where('ulid', $ulid)
            ->whereIn('id', InventoryScope::warehouseIds($user))
            ->first();

        if ($warehouse === null) {
            throw ValidationException::withMessages([$field => 'The selected warehouse does not exist.']);
        }

        return $warehouse;
    }

    protected function warehouseOfOrganization(OrganizationMember $user, string $ulid, string $field): Warehouse
    {
        $warehouse = Warehouse::query()->where('organization_id', $user->organizationId())->where('ulid', $ulid)->first();

        if ($warehouse === null) {
            throw ValidationException::withMessages([$field => 'The selected warehouse does not exist.']);
        }

        return $warehouse;
    }

    /**
     * Product filters by public id, part number (normalised prefix) and barcode.
     *
     * @return array<string, \Closure>
     */
    protected function productFilters(string $column = 'product_id'): array
    {
        return [
            'product_id' => fn (Builder $query, string $ulid) => $query->whereIn($column, Product::query()->select('id')->where('ulid', $ulid)),
            'part_number' => fn (Builder $query, string $value) => $query->whereIn($column, Product::query()->select('id')
                ->where('part_number_normalized', 'like', addcslashes(Product::normalizePartNumber($value), '%_\\').'%')),
            'barcode' => fn (Builder $query, string $value) => $query->whereIn($column, Product::query()->select('id')->where('barcode', $value)),
        ];
    }

    protected function warehouseFilter(string $column = 'warehouse_id'): \Closure
    {
        return fn (Builder $query, string $ulid) => $query->whereIn($column, Warehouse::query()->select('id')->where('ulid', $ulid));
    }

    protected function locationFilter(string $column = 'warehouse_location_id'): \Closure
    {
        return fn (Builder $query, string $ulid) => $query->whereIn($column, WarehouseLocation::query()->select('id')->where('ulid', $ulid));
    }

    /**
     * Search term over product part number (normalised prefix), description and barcode.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    protected function productSearch(Builder $query, string $term, string $column = 'product_id'): void
    {
        $normalized = Product::normalizePartNumber($term);
        $query->whereIn($column, Product::query()->select('id')->where(function (Builder $products) use ($term, $normalized): void {
            if ($normalized !== '') {
                $products->orWhere('part_number_normalized', 'like', addcslashes($normalized, '%_\\').'%');
            }
            $products->orWhere('description', 'like', '%'.addcslashes($term, '%_\\').'%')
                ->orWhere('barcode', $term);
        }));
    }

    /**
     * @param  class-string<\BackedEnum>  $enum
     */
    protected function assertEnum(string $enum, string $value, string $field): void
    {
        if ($enum::tryFrom($value) === null) {
            throw ValidationException::withMessages([$field => "Unknown value '{$value}'."]);
        }
    }

    protected function date(string $value): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw ValidationException::withMessages(['filter' => 'Dates must be YYYY-MM-DD.']);
        }

        return $value;
    }
}
