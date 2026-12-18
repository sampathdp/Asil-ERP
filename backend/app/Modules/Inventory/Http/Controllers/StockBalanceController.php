<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Http\Resources\StockBalanceResource;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Organization\Models\Branch;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StockBalanceController extends Controller
{
    use ResolvesInventoryRecords;

    /**
     * Stock on hand per product, warehouse and location.
     *
     * Only rows with stock are listed unless filter[include_empty]=1.
     * Search: part number, description, barcode. Filters: product_id,
     * part_number, barcode, warehouse_id, location_id, branch_id, category_id,
     * include_empty. Sort: part_number, warehouse, quantity, updated_at.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var OrganizationMember $user */
        $user = $request->user();
        $includeEmpty = $request->input('filter.include_empty') === '1';

        $query = StockBalance::query()
            ->select('stock_balances.*')
            ->join('products', 'products.id', '=', 'stock_balances.product_id')
            ->join('warehouses', 'warehouses.id', '=', 'stock_balances.warehouse_id')
            ->where('stock_balances.organization_id', $user->organizationId())
            ->whereIn('stock_balances.warehouse_id', InventoryScope::warehouseIds($user))
            ->when(! $includeEmpty, fn (Builder $query) => $query->where('stock_balances.quantity_on_hand', '>', 0))
            ->with(['product.unit', 'warehouse', 'location', 'pool']);

        $balances = ListQuery::for($query, $request)
            ->searchUsing(fn (Builder $query, string $term) => $this->productSearch($query, $term, 'stock_balances.product_id'))
            ->filters([
                ...$this->productFilters('stock_balances.product_id'),
                'warehouse_id' => $this->warehouseFilter('stock_balances.warehouse_id'),
                'location_id' => $this->locationFilter('stock_balances.warehouse_location_id'),
                'branch_id' => fn (Builder $query, string $ulid) => $query->whereIn('warehouses.branch_id', Branch::query()->select('id')->where('ulid', $ulid)),
                'category_id' => fn (Builder $query, string $ulid) => $query->whereIn('products.category_id', ProductCategory::query()->select('id')->where('ulid', $ulid)),
                'include_empty' => fn () => null,
            ])
            ->sorts([
                'part_number' => 'products.part_number_normalized',
                'warehouse' => 'warehouses.code',
                'quantity' => 'stock_balances.quantity_on_hand',
                'updated_at' => 'stock_balances.updated_at',
            ], ['part_number', 'warehouse'])
            ->paginate();

        return StockBalanceResource::collection($balances);
    }
}
