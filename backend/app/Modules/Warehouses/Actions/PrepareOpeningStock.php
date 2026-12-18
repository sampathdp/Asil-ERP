<?php

namespace App\Modules\Warehouses\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Warehouses\Enums\OpeningStockStatus;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use App\Modules\Warehouses\Models\OpeningStockLine;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opening stock preparation. Nothing here changes stock: a submitted batch is
 * the reviewed input for the posting step of the inventory phase.
 *
 * Rules: lines can only change while the batch is a draft (the batch row is
 * locked for every change); the product must be active; the location must be
 * an active location of the batch's warehouse; a product appears once per
 * location; quantities are positive and whole for units without decimals;
 * submitting needs at least one line.
 */
final class PrepareOpeningStock
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function createBatch(OrganizationMember $actor, Warehouse $warehouse, string $asOfDate, ?string $notes): OpeningStockBatch
    {
        return DB::transaction(function () use ($actor, $warehouse, $asOfDate, $notes): OpeningStockBatch {
            $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($warehouse->id);
            if (! $warehouse->is_active) {
                throw ValidationException::withMessages(['warehouse_id' => 'Opening stock can only be prepared for an active warehouse.']);
            }

            $batch = new OpeningStockBatch(['as_of_date' => $asOfDate, 'notes' => $notes]);
            $batch->organization_id = $warehouse->organization_id;
            $batch->warehouse_id = $warehouse->id;
            $batch->status = OpeningStockStatus::Draft;
            $batch->prepared_by = (int) $actor->getAuthIdentifier();
            $batch->save();

            $this->audit->record('opening_stock.batch_created', 'warehouses', $batch, [], [
                'warehouse' => $warehouse->code,
                'as_of_date' => $asOfDate,
                'notes' => $notes,
            ]);

            return $batch;
        });
    }

    public function updateBatch(OpeningStockBatch $batch, string $asOfDate, ?string $notes): OpeningStockBatch
    {
        return DB::transaction(function () use ($batch, $asOfDate, $notes): OpeningStockBatch {
            $batch = $this->lockDraft($batch);
            $batch->fill(['as_of_date' => $asOfDate, 'notes' => $notes])->save();
            $this->audit->recordUpdate('opening_stock.batch_updated', 'warehouses', $batch);

            return $batch;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function addLine(OpeningStockBatch $batch, array $validated): OpeningStockLine
    {
        return DB::transaction(function () use ($batch, $validated): OpeningStockLine {
            $batch = $this->lockDraft($batch);

            $line = new OpeningStockLine;
            $line->opening_stock_batch_id = $batch->id;
            $this->applyLine($batch, $line, $validated);
            $line->save();

            $this->audit->record('opening_stock.line_added', 'warehouses', $batch, [], $this->lineSnapshot($line));

            return $line;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateLine(OpeningStockBatch $batch, OpeningStockLine $line, array $validated): OpeningStockLine
    {
        return DB::transaction(function () use ($batch, $line, $validated): OpeningStockLine {
            $batch = $this->lockDraft($batch);
            $line = OpeningStockLine::query()->lockForUpdate()->findOrFail($line->id);
            $before = $this->lineSnapshot($line);

            $this->applyLine($batch, $line, $validated);
            $line->save();

            $this->audit->record('opening_stock.line_updated', 'warehouses', $batch, $before, $this->lineSnapshot($line));

            return $line;
        });
    }

    public function removeLine(OpeningStockBatch $batch, OpeningStockLine $line): void
    {
        DB::transaction(function () use ($batch, $line): void {
            $batch = $this->lockDraft($batch);
            $line = OpeningStockLine::query()->lockForUpdate()->findOrFail($line->id);
            $before = $this->lineSnapshot($line);
            $line->delete();

            $this->audit->record('opening_stock.line_removed', 'warehouses', $batch, $before, []);
        });
    }

    public function submit(OrganizationMember $actor, OpeningStockBatch $batch): OpeningStockBatch
    {
        return DB::transaction(function () use ($actor, $batch): OpeningStockBatch {
            $batch = OpeningStockBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $batch->status->assertCanTransitionTo(OpeningStockStatus::Submitted);

            if (! $batch->lines()->exists()) {
                throw new BusinessRuleViolation('Add at least one line before submitting.', 'OPENING_STOCK_EMPTY');
            }

            $batch->status = OpeningStockStatus::Submitted;
            $batch->submitted_by = (int) $actor->getAuthIdentifier();
            $batch->submitted_at = now();
            $batch->save();

            $this->audit->recordUpdate('opening_stock.submitted', 'warehouses', $batch, ['lines' => $batch->lines()->count()]);

            return $batch;
        });
    }

    public function reopen(OpeningStockBatch $batch, string $reason): OpeningStockBatch
    {
        return DB::transaction(function () use ($batch, $reason): OpeningStockBatch {
            $batch = OpeningStockBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $batch->status->assertCanTransitionTo(OpeningStockStatus::Draft);

            $batch->status = OpeningStockStatus::Draft;
            $batch->submitted_by = null;
            $batch->submitted_at = null;
            $batch->save();

            $this->audit->recordUpdate('opening_stock.reopened', 'warehouses', $batch, ['reason' => $reason]);

            return $batch;
        });
    }

    private function lockDraft(OpeningStockBatch $batch): OpeningStockBatch
    {
        $batch = OpeningStockBatch::query()->lockForUpdate()->findOrFail($batch->id);

        if ($batch->status !== OpeningStockStatus::Draft) {
            throw new BusinessRuleViolation('Only draft batches can be changed. Reopen the batch first.', 'OPENING_STOCK_LOCKED');
        }

        return $batch;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function applyLine(OpeningStockBatch $batch, OpeningStockLine $line, array $validated): void
    {
        $product = Product::query()->with('unit')
            ->where('organization_id', $batch->organization_id)
            ->where('ulid', (string) $validated['product_id'])
            ->first();

        if ($product === null) {
            throw ValidationException::withMessages(['product_id' => 'The selected product does not exist.']);
        }
        if (! $product->is_active) {
            throw ValidationException::withMessages(['product_id' => 'The selected product is inactive.']);
        }

        $locationId = null;
        if (! empty($validated['location_id'])) {
            $location = WarehouseLocation::query()
                ->where('warehouse_id', $batch->warehouse_id)
                ->where('ulid', (string) $validated['location_id'])
                ->first();
            if ($location === null || ! $location->is_active) {
                throw ValidationException::withMessages(['location_id' => 'Choose an active location of this warehouse.']);
            }
            $locationId = $location->id;
        }

        $quantity = BigDecimal::of((string) $validated['quantity']);
        if (! $quantity->isPositive()) {
            throw ValidationException::withMessages(['quantity' => 'The quantity must be greater than zero.']);
        }
        if (! $product->unit->allows_decimal && ! $quantity->getFractionalPart()->isZero()) {
            throw ValidationException::withMessages(['quantity' => "Quantities in {$product->unit->name} must be whole numbers."]);
        }

        $duplicate = OpeningStockLine::query()
            ->where('opening_stock_batch_id', $batch->id)
            ->where('product_id', $product->id)
            ->when($locationId === null, fn ($query) => $query->whereNull('warehouse_location_id'), fn ($query) => $query->where('warehouse_location_id', $locationId))
            ->when($line->exists, fn ($query) => $query->whereKeyNot($line->id))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['product_id' => 'This product is already listed for this location. Edit the existing line instead.']);
        }

        $currency = (string) Organization::query()->whereKey($batch->organization_id)->value('base_currency');
        $line->product_id = $product->id;
        $line->warehouse_location_id = $locationId;
        $line->quantity = (string) $quantity->toScale(4);
        $line->currency_code = $currency;
        $line->unit_cost = isset($validated['unit_cost']) ? Amounts::parse((string) $validated['unit_cost'], $currency) : null;
        $line->notes = $validated['notes'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function lineSnapshot(OpeningStockLine $line): array
    {
        return [
            'line' => $line->ulid,
            'product_id' => $line->product_id,
            'warehouse_location_id' => $line->warehouse_location_id,
            'quantity' => $line->quantity,
            'unit_cost' => $line->unit_cost === null ? null : (string) $line->unit_cost->getAmount(),
            'notes' => $line->notes,
        ];
    }
}
