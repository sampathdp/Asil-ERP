<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Enums\StockAdjustmentStatus;
use App\Modules\Inventory\Enums\StockTransferStatus;
use App\Modules\Inventory\Http\Resources\InventorySummaryResource;
use App\Modules\Inventory\InventoryPermissions as P;
use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;

class InventoryDashboardController extends Controller
{
    /**
     * Inventory dashboard: stock per warehouse, work waiting for the user, latest postings.
     */
    public function summary(Request $request): InventorySummaryResource
    {
        /** @var OrganizationMember $user */
        $user = $request->user();
        $scope = InventoryScope::warehouseIds($user);

        $warehouses = Warehouse::query()->whereIn('id', $scope)->orderBy('code')->get();
        $balances = StockBalance::query()->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
            ->where('quantity_on_hand', '>', 0)->get(['warehouse_id', 'product_id', 'quantity_on_hand']);
        $pools = ProductCostPool::query()->whereIn('product_id', $balances->pluck('product_id')->unique())->get()->keyBy('product_id');

        $total = BigDecimal::zero();
        $rows = [];
        foreach ($warehouses as $warehouse) {
            $value = BigDecimal::zero();
            $own = $balances->where('warehouse_id', $warehouse->id);
            foreach ($own as $balance) {
                $pool = $pools->get($balance->product_id);
                if ($pool !== null && BigDecimal::of($pool->quantity)->isPositive()) {
                    $value = $value->plus(BigDecimal::of($balance->quantity_on_hand)->multipliedBy($pool->total_value)
                        ->dividedBy($pool->quantity, CostCalculator::SCALE, RoundingMode::HalfUp));
                }
            }
            $total = $total->plus($value);
            $rows[] = [
                'id' => $warehouse->ulid,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'products_in_stock' => $own->pluck('product_id')->unique()->count(),
                'value' => (string) $value->toScale(4),
            ];
        }

        $transfers = fn () => StockTransfer::query()->where('organization_id', $user->organizationId());
        $sourceScope = fn () => InventoryScope::warehouseIds($user);

        return InventorySummaryResource::make([
            'warehouses' => $rows,
            'total_value' => (string) $total->toScale(4),
            'currency' => (string) Organization::query()->whereKey($user->organizationId())->value('base_currency'),
            'products_in_stock' => $balances->pluck('product_id')->unique()->count(),
            'adjustments_awaiting_approval' => $user->can(P::ADJUSTMENTS_VIEW)
                ? StockAdjustment::query()->whereIn('warehouse_id', $sourceScope())->where('status', StockAdjustmentStatus::Submitted)->count()
                : null,
            'transfers_to_approve' => $user->can(P::TRANSFERS_VIEW)
                ? $transfers()->whereIn('source_warehouse_id', $sourceScope())->where('status', StockTransferStatus::Submitted)->count()
                : null,
            'transfers_to_dispatch' => $user->can(P::TRANSFERS_VIEW)
                ? $transfers()->whereIn('source_warehouse_id', $sourceScope())->where('status', StockTransferStatus::Approved)->count()
                : null,
            'transfers_to_receive' => $user->can(P::TRANSFERS_VIEW)
                ? $transfers()->whereIn('destination_warehouse_id', $sourceScope())
                    ->whereIn('status', [StockTransferStatus::Dispatched, StockTransferStatus::PartiallyReceived])->count()
                : null,
            'recent_postings' => $user->can(P::VIEW_LEDGER)
                ? StockPosting::query()->whereIn('warehouse_id', $sourceScope())->with('warehouse')->orderByDesc('id')->limit(10)->get()
                    ->map(fn (StockPosting $posting) => [
                        'id' => $posting->ulid,
                        'reference_number' => $posting->reference_number,
                        'posting_type' => $posting->posting_type->value,
                        'posting_type_label' => $posting->posting_type->label(),
                        'warehouse_code' => $posting->warehouse->code,
                        'transaction_date' => $posting->transaction_date->toDateString(),
                        'posted_at' => $posting->posted_at->toIso8601String(),
                    ])->values()->all()
                : [],
        ]);
    }
}
