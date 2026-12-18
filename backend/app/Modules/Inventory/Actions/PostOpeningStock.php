<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Data\MovementInstruction;
use App\Modules\Inventory\Data\PostingInstruction;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Inventory\Services\PostingReverser;
use App\Modules\Inventory\Services\StockLedger;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Services\DocumentNumberGenerator;
use App\Modules\Warehouses\Enums\OpeningStockStatus;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use App\Modules\Warehouses\Models\OpeningStockLine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Posts a submitted opening stock batch into the stock ledger, atomically:
 * every line becomes an "opening_stock" movement at its unit cost, balances
 * and cost pools are updated, the batch becomes "posted" (final) and gets an
 * OPS number. Any failure rolls everything back.
 *
 * Rules checked before posting (all reported by review()):
 *  - unit cost present and > 0 on every line (decision B5);
 *  - product, warehouse and location active (B16), whole quantities for whole units;
 *  - no posted, unreversed opening stock for the same product and location in
 *    the warehouse (B6);
 *  - as-of date not in the future (B13).
 */
final class PostOpeningStock
{
    public function __construct(
        private readonly StockLedger $ledger,
        private readonly PostingReverser $reverser,
        private readonly DocumentNumberGenerator $numbers,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Pre-posting check without writing anything.
     *
     * @return array{can_post: bool, line_count: int, total_value: string, issues: list<array{line_id: string|null, code: string, message: string}>}
     */
    public function review(OpeningStockBatch $batch): array
    {
        $batch->loadMissing(['warehouse', 'lines.product.unit', 'lines.location']);
        $issues = $this->issues($batch);

        $total = BigDecimal::zero();
        foreach ($batch->lines as $line) {
            if ($line->unit_cost !== null) {
                $total = $total->plus(CostCalculator::extend(BigDecimal::of($line->quantity), $line->unit_cost->getAmount()));
            }
        }

        return [
            'can_post' => $batch->status === OpeningStockStatus::Submitted && $issues === [],
            'line_count' => $batch->lines->count(),
            'total_value' => (string) $total->toScale(CostCalculator::SCALE),
            'issues' => $issues,
        ];
    }

    public function post(OrganizationMember $actor, OpeningStockBatch $batch): OpeningStockBatch
    {
        return DB::transaction(function () use ($actor, $batch): OpeningStockBatch {
            $batch = OpeningStockBatch::query()->lockForUpdate()->findOrFail($batch->id);

            if ($batch->status === OpeningStockStatus::Posted || $batch->status === OpeningStockStatus::Reversed) {
                throw new BusinessRuleViolation('This opening stock batch has already been posted.', 'OPENING_STOCK_ALREADY_POSTED');
            }
            $batch->status->assertCanTransitionTo(OpeningStockStatus::Posted);

            $batch->load(['warehouse', 'lines.product.unit', 'lines.location']);
            $issues = $this->issues($batch);
            if ($issues !== []) {
                $errors = [];
                foreach ($issues as $issue) {
                    $errors[$issue['line_id'] === null ? 'batch' : "lines.{$issue['line_id']}"][] = $issue['message'];
                }
                throw new BusinessRuleViolation(
                    'The batch cannot be posted: '.$issues[0]['message'],
                    $issues[0]['code'],
                    $errors,
                );
            }

            $organization = Organization::query()->findOrFail($batch->organization_id);
            $number = $this->numbers->next($organization, DocumentType::OpeningStock);

            $movements = [];
            foreach ($batch->lines->sortBy('id')->values() as $index => $line) {
                $movements[] = new MovementInstruction(
                    type: MovementType::OpeningStock,
                    productId: $line->product_id,
                    warehouseId: $batch->warehouse_id,
                    locationId: $line->warehouse_location_id,
                    quantity: BigDecimal::of($line->quantity),
                    unitCost: $line->unit_cost?->getAmount(),
                    sourceLineUlid: $line->ulid,
                    field: "lines.{$index}",
                );
            }

            $posting = $this->ledger->post(new PostingInstruction(
                organizationId: $batch->organization_id,
                warehouseId: $batch->warehouse_id,
                type: PostingType::OpeningStock,
                source: $batch,
                referenceNumber: $number,
                transactionDate: $batch->as_of_date->toDateString(),
                postedBy: (int) $actor->getAuthIdentifier(),
                movements: $movements,
                notes: $batch->notes,
            ));

            $batch->status = OpeningStockStatus::Posted;
            $batch->reference_number = $number;
            $batch->posted_by = (int) $actor->getAuthIdentifier();
            $batch->posted_at = now();
            $batch->stock_posting_id = $posting->id;
            $batch->save();

            $this->audit->recordUpdate('opening_stock.posted', 'inventory', $batch, [
                'posting' => $posting->ulid,
                'lines' => count($movements),
                'total_value' => (string) $posting->movements()->sum('total_value'),
            ]);

            return $batch;
        }, attempts: 3);
    }

    public function reverse(OrganizationMember $actor, OpeningStockBatch $batch, string $reason): OpeningStockBatch
    {
        return DB::transaction(function () use ($actor, $batch, $reason): OpeningStockBatch {
            $batch = OpeningStockBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ($batch->status === OpeningStockStatus::Reversed) {
                throw new BusinessRuleViolation('This opening stock batch has already been reversed.', 'ALREADY_REVERSED');
            }
            $batch->status->assertCanTransitionTo(OpeningStockStatus::Reversed);

            $original = StockPosting::query()->findOrFail($batch->stock_posting_id);
            $organization = Organization::query()->findOrFail($batch->organization_id);
            $number = $this->numbers->next($organization, DocumentType::StockReversal);
            $reversal = $this->reverser->reverse($original, $batch, $number, (int) $actor->getAuthIdentifier(), $reason);

            $batch->status = OpeningStockStatus::Reversed;
            $batch->reversed_by = (int) $actor->getAuthIdentifier();
            $batch->reversed_at = now();
            $batch->reversal_reason = $reason;
            $batch->reversal_posting_id = $reversal->id;
            $batch->save();

            $this->audit->recordUpdate('opening_stock.reversed', 'inventory', $batch, [
                'reason' => $reason,
                'reversal_posting' => $reversal->ulid,
                'reversal_reference' => $number,
            ]);

            return $batch;
        }, attempts: 3);
    }

    /**
     * @return list<array{line_id: string|null, code: string, message: string}>
     */
    private function issues(OpeningStockBatch $batch): array
    {
        $issues = [];

        if ($batch->lines->isEmpty()) {
            $issues[] = ['line_id' => null, 'code' => 'OPENING_STOCK_EMPTY', 'message' => 'The batch has no lines.'];
        }
        if ($batch->as_of_date->toDateString() > BusinessDates::today($batch->organization_id)) {
            $issues[] = ['line_id' => null, 'code' => 'TRANSACTION_DATE_IN_FUTURE', 'message' => 'The as-of date is in the future.'];
        }
        if (! $batch->warehouse->is_active) {
            $issues[] = ['line_id' => null, 'code' => 'MASTER_DATA_INACTIVE', 'message' => "Warehouse {$batch->warehouse->code} is inactive."];
        }

        foreach ($batch->lines->sortBy('id') as $line) {
            $part = $line->product->part_number;
            if ($line->unit_cost === null || ! $line->unit_cost->isPositive()) {
                $issues[] = $this->issue($line, 'OPENING_STOCK_COST_REQUIRED', "{$part}: a unit cost greater than zero is required.");
            }
            if (! $line->product->is_active) {
                $issues[] = $this->issue($line, 'MASTER_DATA_INACTIVE', "{$part}: the product is inactive.");
            }
            if ($line->location !== null && ! $line->location->is_active) {
                $issues[] = $this->issue($line, 'MASTER_DATA_INACTIVE', "{$part}: location {$line->location->code} is inactive.");
            }
            if (! $line->product->unit->allows_decimal && BigDecimal::of($line->quantity)->getFractionalPart()->isZero() === false) {
                $issues[] = $this->issue($line, 'QUANTITY_INVALID', "{$part}: quantities in {$line->product->unit->name} must be whole numbers.");
            }
            if ($this->alreadyPosted($batch, $line)) {
                $where = $line->location === null ? 'this warehouse (no location)' : "location {$line->location->code}";
                $issues[] = $this->issue($line, 'OPENING_STOCK_DUPLICATE', "{$part}: opening stock was already posted for {$where}.");
            }
        }

        return $issues;
    }

    /**
     * @return array{line_id: string, code: string, message: string}
     */
    private function issue(OpeningStockLine $line, string $code, string $message): array
    {
        return ['line_id' => $line->ulid, 'code' => $code, 'message' => $message];
    }

    /**
     * Posted (and not reversed) opening stock for the same product and
     * location of this warehouse, from any batch (decision B6).
     */
    private function alreadyPosted(OpeningStockBatch $batch, OpeningStockLine $line): bool
    {
        return StockMovement::query()
            ->where('organization_id', $batch->organization_id)
            ->where('warehouse_id', $batch->warehouse_id)
            ->where('product_id', $line->product_id)
            ->where('movement_type', MovementType::OpeningStock)
            ->when(
                $line->warehouse_location_id === null,
                fn ($query) => $query->whereNull('warehouse_location_id'),
                fn ($query) => $query->where('warehouse_location_id', $line->warehouse_location_id),
            )
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('stock_postings as reversal')
                ->whereColumn('reversal.reverses_posting_id', 'stock_movements.stock_posting_id'))
            ->exists();
    }
}
