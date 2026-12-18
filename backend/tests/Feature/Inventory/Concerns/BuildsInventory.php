<?php

namespace Tests\Feature\Inventory\Concerns;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\PostOpeningStock;
use App\Modules\Inventory\InventoryPermissions as INV;
use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\InventoryReconciler;
use App\Modules\Organization\Enums\BranchType;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Warehouses\Enums\LocationType;
use App\Modules\Warehouses\Enums\OpeningStockStatus;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use App\Modules\Warehouses\Models\OpeningStockLine;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Support\Str;

/**
 * Fixtures for inventory tests: master data created directly, stock put in
 * place through the real posting action.
 */
trait BuildsInventory
{
    protected function branch(string $code = 'HO', ?Organization $organization = null): Branch
    {
        $organization ??= $this->organization();
        $branch = Branch::query()->where('organization_id', $organization->id)->where('code', $code)->first();
        if ($branch !== null) {
            return $branch;
        }

        $branch = new Branch(['code' => $code, 'name' => "Branch {$code}", 'type' => BranchType::Outlet, 'is_active' => true]);
        $branch->organization()->associate($organization);
        $branch->save();

        return $branch;
    }

    protected function makeWarehouse(string $code, ?Branch $branch = null, ?Organization $organization = null): Warehouse
    {
        $organization ??= $this->organization();
        $branch ??= $this->branch('HO', $organization);
        $warehouse = new Warehouse(['code' => $code, 'name' => "Warehouse {$code}"]);
        $warehouse->forceFill(['organization_id' => $organization->id, 'branch_id' => $branch->id, 'is_active' => true])->save();

        return $warehouse;
    }

    protected function makeLocation(Warehouse $warehouse, string $code, bool $active = true): WarehouseLocation
    {
        $location = new WarehouseLocation(['code' => $code, 'name' => "Bin {$code}", 'type' => LocationType::Bin, 'is_active' => $active]);
        $location->warehouse_id = $warehouse->id;
        $location->save();

        return $location;
    }

    protected function makeProduct(string $partNumber, string $unitCode = 'PCS', ?Organization $organization = null, ?string $barcode = null): Product
    {
        $organization ??= $this->organization();
        $unit = UnitOfMeasure::query()->where('organization_id', $organization->id)->where('code', $unitCode)->first();
        if ($unit === null) {
            $unit = new UnitOfMeasure(['code' => $unitCode, 'name' => $unitCode, 'allows_decimal' => $unitCode !== 'PCS', 'is_active' => true]);
            $unit->organization_id = $organization->id;
            $unit->save();
        }

        $product = new Product(['part_number' => $partNumber, 'description' => "Part {$partNumber}", 'barcode' => $barcode]);
        $product->forceFill([
            'organization_id' => $organization->id,
            'part_number_normalized' => Product::normalizePartNumber($partNumber),
            'unit_of_measure_id' => $unit->id,
            'is_active' => true,
        ])->save();

        return $product->load('unit');
    }

    /**
     * A submitted opening stock batch.
     *
     * @param  list<array{0: Product, 1: string, 2: string|null, 3?: WarehouseLocation|null}>  $lines  product, quantity, unit cost, location
     */
    protected function submittedBatch(Warehouse $warehouse, array $lines, string $asOf = '2026-12-01'): OpeningStockBatch
    {
        $batch = new OpeningStockBatch(['as_of_date' => $asOf, 'notes' => null]);
        $batch->forceFill([
            'organization_id' => $warehouse->organization_id,
            'warehouse_id' => $warehouse->id,
            'status' => OpeningStockStatus::Submitted,
            'submitted_at' => now(),
        ])->save();

        $currency = (string) Organization::query()->whereKey($warehouse->organization_id)->value('base_currency');
        foreach ($lines as $line) {
            [$product, $quantity, $cost] = $line;
            $location = $line[3] ?? null;
            $row = new OpeningStockLine;
            $row->forceFill([
                'opening_stock_batch_id' => $batch->id,
                'product_id' => $product->id,
                'warehouse_location_id' => $location?->id,
                'quantity' => $quantity,
                'currency_code' => $currency,
            ]);
            $row->unit_cost = $cost === null ? null : Amounts::parse($cost, $currency);
            $row->save();
        }

        return $batch;
    }

    /**
     * Put stock in place by posting an opening stock batch through the real action.
     */
    protected function stockIn(Warehouse $warehouse, Product $product, string $quantity, string $unitCost, ?WarehouseLocation $location = null): OpeningStockBatch
    {
        $batch = $this->submittedBatch($warehouse, [[$product, $quantity, $unitCost, $location]]);

        return app(PostOpeningStock::class)->post($this->poster($warehouse->organization_id), $batch);
    }

    protected function poster(?int $organizationId = null): User
    {
        $organization = $organizationId === null ? $this->organization() : Organization::query()->findOrFail($organizationId);

        return $this->userWithPermissions([INV::POST_OPENING_STOCK], ['organization_id' => $organization->id]);
    }

    protected function onHand(Product $product, Warehouse $warehouse, ?WarehouseLocation $location = null): string
    {
        return (string) (StockBalance::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $warehouse->id)
            ->where('location_key', $location->id ?? 0)
            ->value('quantity_on_hand') ?? '0.0000');
    }

    /**
     * @return array{quantity: string, value: string}
     */
    protected function pool(Product $product): array
    {
        $pool = ProductCostPool::query()->where('product_id', $product->id)->first();

        return ['quantity' => $pool->quantity ?? '0.0000', 'value' => $pool->total_value ?? '0.0000'];
    }

    protected function assertLedgerReconciles(?int $organizationId = null): void
    {
        $issues = app(InventoryReconciler::class)->check($organizationId ?? $this->organization()->id);
        $this->assertSame([], $issues, 'Balances and cost pools must equal the ledger.');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function inventoryUser(array $permissions, array $attributes = []): User
    {
        return $this->userWithPermissions($permissions, $attributes);
    }

    protected function key(): string
    {
        return (string) Str::uuid();
    }
}
