<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Http\Resources\StockMovementResource;
use App\Modules\Inventory\Http\Resources\StockPostingResource;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Organization\Models\Branch;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class StockLedgerController extends Controller
{
    use ResolvesInventoryRecords;

    private const MOVEMENT_RELATIONS = ['posting:id,ulid', 'product.unit', 'warehouse', 'location', 'branch', 'poster:id,ulid,name', 'reverses:id,ulid'];

    /**
     * The stock ledger: every posted movement (newest first).
     *
     * Search: part number, description, barcode, reference. Filters:
     * product_id, part_number, barcode, warehouse_id, location_id, branch_id,
     * movement_type, reference, date_from, date_to (YYYY-MM-DD, transaction
     * date). Sort: posted_at, transaction_date.
     */
    public function movements(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', StockMovement::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $query = StockMovement::query()
            ->where('organization_id', $user->organizationId())
            ->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
            ->with(self::MOVEMENT_RELATIONS);

        $movements = ListQuery::for($query, $request)
            ->searchUsing(function (Builder $query, string $term): void {
                $query->where(function (Builder $query) use ($term): void {
                    $this->productSearch($query, $term);
                })->orWhere('reference_number', 'like', addcslashes($term, '%_\\').'%');
            })
            ->filters($this->movementFilters())
            ->sorts(['posted_at' => 'id', 'transaction_date' => 'transaction_date'], ['-posted_at'])
            ->paginate();

        return StockMovementResource::collection($movements);
    }

    /**
     * One ledger movement.
     */
    public function movement(StockMovement $stockMovement): StockMovementResource
    {
        Gate::authorize('view', $stockMovement);

        return StockMovementResource::make($stockMovement->load(self::MOVEMENT_RELATIONS));
    }

    /**
     * Postings (one per posted document event), newest first.
     *
     * Filters: posting_type, warehouse_id, reference, source_type
     * (opening_stock_batch, stock_adjustment, stock_transfer,
     * stock_transfer_receipt), source_id (public id of the document), date_from,
     * date_to. Sort: posted_at, transaction_date.
     */
    public function postings(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', StockPosting::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $postings = ListQuery::for(
            StockPosting::query()
                ->where('organization_id', $user->organizationId())
                ->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['warehouse', 'branch', 'poster:id,ulid,name', 'reverses:id,ulid,reference_number', 'reversal:id,ulid,reference_number,reverses_posting_id']),
            $request,
        )
            ->searchUsing(fn (Builder $query, string $term) => $query->where('reference_number', 'like', addcslashes($term, '%_\\').'%'))
            ->filters([
                'posting_type' => function (Builder $query, string $value): void {
                    $this->assertEnum(PostingType::class, $value, 'filter');
                    $query->where('posting_type', $value);
                },
                'warehouse_id' => $this->warehouseFilter(),
                'reference' => fn (Builder $query, string $value) => $query->where('reference_number', $value),
                'source_type' => fn (Builder $query, string $value) => $query->where('source_type', $value),
                'source_id' => fn (Builder $query, string $value) => $query->where('source_ulid', $value),
                'date_from' => fn (Builder $query, string $value) => $query->where('transaction_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('transaction_date', '<=', $this->date($value)),
            ])
            ->sorts(['posted_at' => 'id', 'transaction_date' => 'transaction_date'], ['-posted_at'])
            ->paginate();

        return StockPostingResource::collection($postings);
    }

    /**
     * A posting with all its movements (transaction details).
     */
    public function posting(StockPosting $stockPosting): StockPostingResource
    {
        Gate::authorize('view', $stockPosting);

        return StockPostingResource::make($stockPosting->load([
            'warehouse', 'branch', 'poster:id,ulid,name',
            'reverses:id,ulid,reference_number', 'reversal:id,ulid,reference_number,reverses_posting_id',
            'movements' => fn ($query) => $query->orderBy('id')->with(self::MOVEMENT_RELATIONS),
        ]));
    }

    /**
     * @return array<string, \Closure>
     */
    private function movementFilters(): array
    {
        return [
            ...$this->productFilters(),
            'warehouse_id' => $this->warehouseFilter(),
            'location_id' => $this->locationFilter(),
            'branch_id' => fn (Builder $query, string $ulid) => $query->whereIn('branch_id', Branch::query()->select('id')->where('ulid', $ulid)),
            'movement_type' => function (Builder $query, string $value): void {
                $this->assertEnum(MovementType::class, $value, 'filter');
                $query->where('movement_type', $value);
            },
            'reference' => fn (Builder $query, string $value) => $query->where('reference_number', 'like', addcslashes($value, '%_\\').'%'),
            'date_from' => fn (Builder $query, string $value) => $query->where('transaction_date', '>=', $this->date($value)),
            'date_to' => fn (Builder $query, string $value) => $query->where('transaction_date', '<=', $this->date($value)),
        ];
    }
}
