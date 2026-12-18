<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Enums\AdjustmentDirection;
use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\StockAdjustmentStatus;
use App\Modules\Inventory\Enums\StockTransferStatus;
use App\Modules\Inventory\Http\Resources\InventoryJson;
use App\Modules\Inventory\Http\Resources\ProductStockReportResource;
use App\Modules\Inventory\Http\Resources\StockAdjustmentReportResource;
use App\Modules\Inventory\Http\Resources\StockMovementResource;
use App\Modules\Inventory\Http\Resources\StockTransferReportResource;
use App\Modules\Inventory\Http\Resources\WarehouseStockReportResource;
use App\Modules\Inventory\InventoryPermissions;
use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Models\StockAdjustmentLine;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockTransferLine;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Inventory reports. Every figure is calculated here from the ledger-backed
 * tables; values (costs) appear only with inventory.view_costs. Lists are
 * paginated; meta.totals covers every row matching the filters, not only the
 * current page.
 */
class InventoryReportController extends Controller
{
    use ResolvesInventoryRecords;

    /**
     * Current stock per product: on hand in the user's warehouses, in transit,
     * average cost and value.
     *
     * Search: part number, description, barcode. Filters: product_id,
     * part_number, barcode, category_id, warehouse_id (on hand in one
     * warehouse), include_empty. Sort: part_number, description.
     */
    public function currentStock(Request $request): AnonymousResourceCollection
    {
        return $this->productReport($request, false);
    }

    /**
     * Inventory valuation by product (weighted average cost, decision B1).
     *
     * filter[as_of]=YYYY-MM-DD values stock as posted by the end of that day
     * (organisation time zone); available to users not bound to a branch,
     * because the cost pool is organisation-wide. Needs inventory.view_costs.
     */
    public function valuation(Request $request): AnonymousResourceCollection
    {
        if (! InventoryJson::costsVisible($request)) {
            throw new AuthorizationException('The valuation report needs permission to view stock costs.');
        }

        $asOf = $request->input('filter.as_of');
        if (is_string($asOf) && $asOf !== '') {
            return $this->valuationAsOf($request, $this->date($asOf));
        }

        return $this->productReport($request, true);
    }

    /**
     * Stock per warehouse and product (locations summed).
     *
     * Filters: warehouse_id, product_id, part_number, barcode, category_id,
     * include_empty. Sorted by warehouse code, then part number.
     */
    public function warehouseStock(Request $request): AnonymousResourceCollection
    {
        $user = $this->actor($request);
        $filters = $this->reportFilters($request, ['warehouse_id', 'product_id', 'part_number', 'barcode', 'category_id', 'include_empty']);

        $query = DB::table('stock_balances')
            ->join('products', 'products.id', '=', 'stock_balances.product_id')
            ->join('warehouses', 'warehouses.id', '=', 'stock_balances.warehouse_id')
            ->where('stock_balances.organization_id', $user->organizationId())
            ->whereIn('stock_balances.warehouse_id', InventoryScope::warehouseIds($user)->toBase())
            ->groupBy('warehouses.id', 'products.id')
            ->select('warehouses.id as warehouse_id', 'products.id as product_id')
            ->selectRaw('SUM(stock_balances.quantity_on_hand) as quantity_on_hand');

        $this->applyBaseFilters($query, $filters, 'stock_balances.warehouse_id');
        if (($filters['include_empty'] ?? null) !== '1') {
            $query->havingRaw('SUM(stock_balances.quantity_on_hand) > 0');
        }

        $rows = (clone $query)->orderBy('warehouses.code')->orderBy('products.part_number_normalized')
            ->paginate($this->perPage($request))->withQueryString();

        $products = Product::query()->with('unit')->whereIn('id', collect($rows->items())->pluck('product_id'))->get()->keyBy('id');
        $warehouses = Warehouse::query()->whereIn('id', collect($rows->items())->pluck('warehouse_id'))->get()->keyBy('id');
        $pools = ProductCostPool::query()->whereIn('product_id', $products->keys())->get()->keyBy('product_id');

        $items = collect($rows->items())->map(fn (object $row) => [
            'warehouse' => $warehouses[$row->warehouse_id],
            'product' => $products[$row->product_id],
            'quantity_on_hand' => (string) $row->quantity_on_hand,
            'pool' => $pools->get($row->product_id),
        ]);

        $total = BigDecimal::zero();
        (clone $query)->orderBy('products.id')->orderBy('warehouses.id')->chunk(500, function ($chunk) use (&$total): void {
            $chunkPools = ProductCostPool::query()->whereIn('product_id', $chunk->pluck('product_id')->unique())->get()->keyBy('product_id');
            foreach ($chunk as $row) {
                $total = $total->plus($this->valueAt((string) $row->quantity_on_hand, $chunkPools->get($row->product_id)) ?? BigDecimal::zero());
            }
        });

        return WarehouseStockReportResource::collection($rows->setCollection($items))
            ->additional(['meta' => ['totals' => [
                'rows' => $rows->total(),
                'total_value' => InventoryJson::money($total, $this->currency($user), InventoryJson::costsVisible($request)),
            ]]]);
    }

    /**
     * Stock movements with totals (the ledger, for reporting).
     *
     * Filters as the stock ledger (product_id, part_number, barcode,
     * warehouse_id, location_id, movement_type, reference, date_from, date_to).
     * Quantity totals are given only when filtered to one product.
     */
    public function movements(Request $request): AnonymousResourceCollection
    {
        return $this->movementReport($request, null);
    }

    /**
     * Posted opening stock (movement type opening_stock) with totals.
     */
    public function openingStock(Request $request): AnonymousResourceCollection
    {
        return $this->movementReport($request, MovementType::OpeningStock);
    }

    /**
     * Stock adjustment lines with their document, reason and posted value.
     *
     * Filters: status (default posted), reason, warehouse_id, date_from,
     * date_to, product_id, part_number, barcode. Sort: transaction_date.
     */
    public function adjustments(Request $request): AnonymousResourceCollection
    {
        $user = $this->actor($request);
        $status = $request->input('filter.status', StockAdjustmentStatus::Posted->value);

        $query = StockAdjustmentLine::query()
            ->select('stock_adjustment_lines.*')
            ->join('stock_adjustments', 'stock_adjustments.id', '=', 'stock_adjustment_lines.stock_adjustment_id')
            ->where('stock_adjustments.organization_id', $user->organizationId())
            ->whereIn('stock_adjustments.warehouse_id', InventoryScope::warehouseIds($user))
            ->with(['adjustment.warehouse', 'product.unit', 'location']);

        $list = ListQuery::for($query, $request)
            ->filters([
                ...$this->productFilters('stock_adjustment_lines.product_id'),
                'status' => function (Builder $query, string $value): void {
                    $this->assertEnum(StockAdjustmentStatus::class, $value, 'filter');
                },
                'reason' => function (Builder $query, string $value): void {
                    $this->assertEnum(AdjustmentReason::class, $value, 'filter');
                    $query->where('stock_adjustments.reason', $value);
                },
                'warehouse_id' => $this->warehouseFilter('stock_adjustments.warehouse_id'),
                'date_from' => fn (Builder $query, string $value) => $query->where('stock_adjustments.transaction_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('stock_adjustments.transaction_date', '<=', $this->date($value)),
            ])
            ->sorts(['transaction_date' => 'stock_adjustments.transaction_date'], ['-transaction_date']);
        if (is_string($status) && $status !== '' && $status !== 'all') {
            $this->assertEnum(StockAdjustmentStatus::class, $status, 'filter');
            $query->where('stock_adjustments.status', $status);
        }

        $values = fn (iterable $lines) => StockMovement::query()
            ->whereIn('source_line_ulid', collect($lines)->pluck('ulid'))
            ->whereIn('movement_type', [MovementType::AdjustmentIn, MovementType::AdjustmentOut])
            ->pluck('total_value', 'source_line_ulid');

        $increase = BigDecimal::zero();
        $decrease = BigDecimal::zero();
        $list->constrainedQuery()->orderBy('stock_adjustment_lines.id')->chunk(500, function (Collection $lines) use ($values, &$increase, &$decrease): void {
            $posted = $values($lines);
            foreach ($lines as $line) {
                $value = $posted->get($line->ulid);
                if ($value === null) {
                    continue;
                }
                if ($line->direction === AdjustmentDirection::Increase) {
                    $increase = $increase->plus($value);
                } else {
                    $decrease = $decrease->plus($value);
                }
            }
        });

        $page = $list->paginate();
        $posted = $values($page->items());
        foreach ($page->items() as $line) {
            $line->setAttribute('posted_value', $posted->get($line->ulid));
        }

        $costs = InventoryJson::costsVisible($request);
        $currency = $this->currency($user);

        return StockAdjustmentReportResource::collection($page)->additional(['meta' => ['totals' => [
            'rows' => $page->total(),
            'increase_value' => InventoryJson::money($increase, $currency, $costs),
            'decrease_value' => InventoryJson::money($decrease, $currency, $costs),
        ]]]);
    }

    /**
     * Transfer lines with dispatched, received, lost and outstanding quantities.
     *
     * Filters: status, source_warehouse_id, destination_warehouse_id,
     * date_from, date_to, product_id, part_number, barcode. Sort: transaction_date.
     */
    public function transfers(Request $request): AnonymousResourceCollection
    {
        $user = $this->actor($request);
        $scope = InventoryScope::warehouseIds($user);

        $query = StockTransferLine::query()
            ->select('stock_transfer_lines.*')
            ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_lines.stock_transfer_id')
            ->where('stock_transfers.organization_id', $user->organizationId())
            ->where(fn (Builder $query) => $query->whereIn('stock_transfers.source_warehouse_id', $scope)
                ->orWhereIn('stock_transfers.destination_warehouse_id', InventoryScope::warehouseIds($user)))
            ->with(['transfer.sourceWarehouse', 'transfer.destinationWarehouse', 'product.unit', 'sourceLocation', 'destinationLocation']);

        $list = ListQuery::for($query, $request)
            ->filters([
                ...$this->productFilters('stock_transfer_lines.product_id'),
                'status' => function (Builder $query, string $value): void {
                    $this->assertEnum(StockTransferStatus::class, $value, 'filter');
                    $query->where('stock_transfers.status', $value);
                },
                'source_warehouse_id' => $this->warehouseFilter('stock_transfers.source_warehouse_id'),
                'destination_warehouse_id' => $this->warehouseFilter('stock_transfers.destination_warehouse_id'),
                'date_from' => fn (Builder $query, string $value) => $query->where('stock_transfers.transaction_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('stock_transfers.transaction_date', '<=', $this->date($value)),
            ])
            ->sorts(['transaction_date' => 'stock_transfers.transaction_date'], ['-transaction_date']);

        $inTransit = BigDecimal::zero();
        $list->constrainedQuery()->orderBy('stock_transfer_lines.id')->chunk(500, function (Collection $lines) use (&$inTransit): void {
            foreach ($lines as $line) {
                if ($line->dispatch_unit_cost !== null) {
                    $inTransit = $inTransit->plus(CostCalculator::extend($line->outstandingQuantity(), BigDecimal::of($line->dispatch_unit_cost)));
                }
            }
        });

        $page = $list->paginate();

        return StockTransferReportResource::collection($page)->additional(['meta' => ['totals' => [
            'rows' => $page->total(),
            'in_transit_value' => InventoryJson::money($inTransit, $this->currency($user), InventoryJson::costsVisible($request)),
        ]]]);
    }

    private function productReport(Request $request, bool $valuation): AnonymousResourceCollection
    {
        $user = $this->actor($request);
        $warehouseUlid = $request->input('filter.warehouse_id');
        $warehouseIds = InventoryScope::warehouseIds($user);
        if (is_string($warehouseUlid) && $warehouseUlid !== '') {
            $warehouseIds->where('ulid', $warehouseUlid);
        }

        $onHand = StockBalance::query()->selectRaw('COALESCE(SUM(quantity_on_hand), 0)')
            ->whereColumn('stock_balances.product_id', 'products.id')
            ->whereIn('warehouse_id', clone $warehouseIds);
        $inTransit = StockTransferLine::query()
            ->selectRaw('COALESCE(SUM(dispatched_quantity - received_quantity - lost_quantity), 0)')
            ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_lines.stock_transfer_id')
            ->whereColumn('stock_transfer_lines.product_id', 'products.id')
            ->whereIn('stock_transfers.status', [StockTransferStatus::Dispatched, StockTransferStatus::PartiallyReceived])
            ->where(fn (Builder $query) => $query->whereIn('stock_transfers.source_warehouse_id', clone $warehouseIds)
                ->orWhereIn('stock_transfers.destination_warehouse_id', clone $warehouseIds));

        $query = Product::query()
            ->select('products.*')
            ->selectSub($onHand, 'on_hand')
            ->selectSub($inTransit, 'in_transit')
            ->where('products.organization_id', $user->organizationId())
            ->with('unit');

        $includeEmpty = $request->input('filter.include_empty') === '1';
        if (! $includeEmpty) {
            $query->where(fn (Builder $query) => $query
                ->whereExists(fn (QueryBuilder $sub) => $sub->selectRaw('1')->from('stock_balances')
                    ->whereColumn('stock_balances.product_id', 'products.id')
                    ->where('stock_balances.quantity_on_hand', '>', 0)
                    ->whereIn('stock_balances.warehouse_id', (clone $warehouseIds)->toBase()))
                ->orWhereExists(fn (QueryBuilder $sub) => $sub->selectRaw('1')->from('stock_transfer_lines')
                    ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_lines.stock_transfer_id')
                    ->whereColumn('stock_transfer_lines.product_id', 'products.id')
                    ->whereIn('stock_transfers.status', [StockTransferStatus::Dispatched->value, StockTransferStatus::PartiallyReceived->value])
                    ->where(fn (QueryBuilder $q) => $q->whereIn('stock_transfers.source_warehouse_id', (clone $warehouseIds)->toBase())
                        ->orWhereIn('stock_transfers.destination_warehouse_id', (clone $warehouseIds)->toBase()))));
        }

        $list = ListQuery::for($query, $request)
            ->searchUsing(fn (Builder $query, string $term) => $this->productSearch($query, $term, 'products.id'))
            ->filters([
                ...$this->productFilters('products.id'),
                'category_id' => fn (Builder $query, string $ulid) => $query->whereIn('products.category_id', ProductCategory::query()->select('id')->where('ulid', $ulid)),
                'warehouse_id' => fn () => null,
                'include_empty' => fn () => null,
                'as_of' => fn () => null,
            ])
            ->sorts(['part_number' => 'products.part_number_normalized', 'description' => 'products.description'], ['part_number']);

        $total = BigDecimal::zero();
        $list->constrainedQuery()->orderBy('products.id')->chunk(500, function (Collection $products) use (&$total): void {
            $pools = ProductCostPool::query()->whereIn('product_id', $products->modelKeys())->get()->keyBy('product_id');
            foreach ($products as $product) {
                $quantity = BigDecimal::of((string) $product->getAttribute('on_hand'))->plus((string) $product->getAttribute('in_transit'));
                $total = $total->plus($this->valueAt((string) $quantity, $pools->get($product->id)) ?? BigDecimal::zero());
            }
        });

        $page = $list->paginate();
        $pools = ProductCostPool::query()->whereIn('product_id', collect($page->items())->pluck('id'))->get()->keyBy('product_id');
        foreach ($page->items() as $product) {
            $product->setRelation('costPool', $pools->get($product->id));
        }

        return ProductStockReportResource::collection($page)->additional(['meta' => ['totals' => [
            'products' => $page->total(),
            'total_value' => InventoryJson::money($total, $this->currency($user), InventoryJson::costsVisible($request)),
            'as_of' => null,
        ]]]);
    }

    private function valuationAsOf(Request $request, string $asOf): AnonymousResourceCollection
    {
        $user = $this->actor($request);
        if (InventoryScope::isBranchRestricted($user)) {
            throw ValidationException::withMessages(['filter' => 'A valuation as of a past date covers the whole organisation; it is not available to branch-bound users.']);
        }

        $timezone = (string) Organization::query()->whereKey($user->organizationId())->value('timezone');
        $cutoff = Carbon::parse($asOf.' 23:59:59.999999', $timezone)->utc();

        $last = StockMovement::query()->selectRaw('MAX(id)')
            ->where('organization_id', $user->organizationId())
            ->where('posted_at', '<=', $cutoff)
            ->groupBy('product_id');
        $snapshots = StockMovement::query()->whereIn('id', $last)->where('pool_quantity_after', '>', 0)
            ->get(['product_id', 'pool_quantity_after', 'pool_value_after'])->keyBy('product_id');

        $query = Product::query()->where('organization_id', $user->organizationId())
            ->whereIn('id', $snapshots->keys())->with('unit');

        $list = ListQuery::for($query, $request)
            ->searchUsing(fn (Builder $query, string $term) => $this->productSearch($query, $term, 'products.id'))
            ->filters([
                ...$this->productFilters('products.id'),
                'category_id' => fn (Builder $query, string $ulid) => $query->whereIn('products.category_id', ProductCategory::query()->select('id')->where('ulid', $ulid)),
                'as_of' => fn () => null,
            ])
            ->sorts(['part_number' => 'products.part_number_normalized', 'description' => 'products.description'], ['part_number']);

        $total = BigDecimal::zero();
        foreach ($list->constrainedQuery()->pluck('id') as $productId) {
            $total = $total->plus((string) $snapshots[$productId]->pool_value_after);
        }

        $page = $list->paginate();
        foreach ($page->items() as $product) {
            $snapshot = $snapshots[$product->id];
            $pool = new ProductCostPool(['quantity' => $snapshot->pool_quantity_after, 'total_value' => $snapshot->pool_value_after, 'currency_code' => $this->currency($user)]);
            $product->setAttribute('on_hand', null);
            $product->setAttribute('in_transit', null);
            $product->setAttribute('total_quantity', $snapshot->pool_quantity_after);
            $product->setRelation('costPool', $pool);
        }

        return ProductStockReportResource::collection($page)->additional(['meta' => ['totals' => [
            'products' => $page->total(),
            'total_value' => InventoryJson::money($total, $this->currency($user)),
            'as_of' => $asOf,
        ]]]);
    }

    private function movementReport(Request $request, ?MovementType $type): AnonymousResourceCollection
    {
        $user = $this->actor($request);
        $query = StockMovement::query()
            ->where('organization_id', $user->organizationId())
            ->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
            ->when($type !== null, fn (Builder $query) => $query->where('movement_type', $type))
            ->with(['posting:id,ulid', 'product.unit', 'warehouse', 'location', 'branch', 'poster:id,ulid,name', 'reverses:id,ulid']);

        $list = ListQuery::for($query, $request)
            ->searchUsing(function (Builder $query, string $term): void {
                $query->where(fn (Builder $query) => $this->productSearch($query, $term))
                    ->orWhere('reference_number', 'like', addcslashes($term, '%_\\').'%');
            })
            ->filters([
                ...$this->productFilters(),
                'warehouse_id' => $this->warehouseFilter(),
                'location_id' => $this->locationFilter(),
                'movement_type' => function (Builder $query, string $value) use ($type): void {
                    $this->assertEnum(MovementType::class, $value, 'filter');
                    if ($type === null) {
                        $query->where('movement_type', $value);
                    }
                },
                'reference' => fn (Builder $query, string $value) => $query->where('reference_number', 'like', addcslashes($value, '%_\\').'%'),
                'date_from' => fn (Builder $query, string $value) => $query->where('transaction_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('transaction_date', '<=', $this->date($value)),
            ])
            ->sorts(['posted_at' => 'id', 'transaction_date' => 'transaction_date'], ['-posted_at']);

        $sums = $list->constrainedQuery()->toBase()->selectRaw('
            COUNT(*) AS movement_count,
            COALESCE(SUM(quantity_in), 0) AS quantity_in,
            COALESCE(SUM(quantity_out), 0) AS quantity_out,
            COALESCE(SUM(CASE WHEN quantity_in > 0 THEN total_value ELSE 0 END), 0) AS value_in,
            COALESCE(SUM(CASE WHEN quantity_out > 0 THEN total_value ELSE 0 END), 0) AS value_out
        ')->first();

        $singleProduct = is_string($request->input('filter.product_id')) && $request->input('filter.product_id') !== '';
        $costs = InventoryJson::costsVisible($request);
        $currency = $this->currency($user);
        $page = $list->paginate();

        return StockMovementResource::collection($page)->additional(['meta' => ['totals' => [
            'rows' => (int) ($sums->movement_count ?? 0),
            /** Only when filtered to one product (quantities of different units do not add up). */
            'quantity_in' => $singleProduct ? (string) BigDecimal::of((string) $sums->quantity_in)->toScale(4) : null,
            'quantity_out' => $singleProduct ? (string) BigDecimal::of((string) $sums->quantity_out)->toScale(4) : null,
            'value_in' => InventoryJson::money((string) ($sums->value_in ?? '0'), $currency, $costs),
            'value_out' => InventoryJson::money((string) ($sums->value_out ?? '0'), $currency, $costs),
        ]]]);
    }

    /**
     * @param  array<string, string>  $filters
     */
    private function applyBaseFilters(QueryBuilder $query, array $filters, string $warehouseColumn): void
    {
        foreach ($filters as $name => $value) {
            match ($name) {
                'warehouse_id' => $query->whereIn($warehouseColumn, Warehouse::query()->select('id')->where('ulid', $value)->toBase()),
                'product_id' => $query->where('products.ulid', $value),
                'part_number' => $query->where('products.part_number_normalized', 'like', addcslashes(Product::normalizePartNumber($value), '%_\\').'%'),
                'barcode' => $query->where('products.barcode', $value),
                'category_id' => $query->whereIn('products.category_id', ProductCategory::query()->select('id')->where('ulid', $value)->toBase()),
                default => null,
            };
        }
    }

    /**
     * Validated filter[...] values for reports that do not use ListQuery.
     *
     * @param  list<string>  $allowed
     * @return array<string, string>
     */
    private function reportFilters(Request $request, array $allowed): array
    {
        $requested = $request->query('filter', []);
        if (! is_array($requested)) {
            throw ValidationException::withMessages(['filter' => 'The filter parameter must be an object.']);
        }

        $filters = [];
        foreach ($requested as $name => $value) {
            if (! in_array($name, $allowed, true)) {
                throw ValidationException::withMessages(['filter' => "Filtering by '{$name}' is not supported."]);
            }
            if (is_scalar($value) && (string) $value !== '') {
                $filters[(string) $name] = (string) $value;
            }
        }

        return $filters;
    }

    private function perPage(Request $request): int
    {
        $perPage = (int) $request->integer('per_page', (int) config('erp.pagination.default_per_page'));

        return max(1, min($perPage, (int) config('erp.pagination.max_per_page')));
    }

    private function valueAt(string $quantity, ?ProductCostPool $pool): ?BigDecimal
    {
        if ($pool === null || ! BigDecimal::of($pool->quantity)->isPositive()) {
            return null;
        }

        return BigDecimal::of($quantity)->multipliedBy($pool->total_value)
            ->dividedBy($pool->quantity, CostCalculator::SCALE, RoundingMode::HalfUp);
    }

    private function currency(OrganizationMember $user): string
    {
        return (string) Organization::query()->whereKey($user->organizationId())->value('base_currency');
    }

    private function actor(Request $request): OrganizationMember
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        if (! $user->can(InventoryPermissions::VIEW_REPORTS)) {
            throw new AuthorizationException;
        }

        return $user;
    }
}
