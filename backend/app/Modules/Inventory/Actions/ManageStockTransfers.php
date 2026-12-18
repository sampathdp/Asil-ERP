<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Data\MovementInstruction;
use App\Modules\Inventory\Data\PostingInstruction;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Enums\StockTransferStatus;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Models\StockTransferLine;
use App\Modules\Inventory\Models\StockTransferReceipt;
use App\Modules\Inventory\Models\StockTransferReceiptLine;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Inventory\Services\StockLedger;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Services\DocumentNumberGenerator;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Warehouse transfers (decisions B10, B11):
 *
 *   draft -> submitted -> approved -> dispatched -> partially_received -> received
 *                                               \-> closed_short (shortage written off)
 *
 * Creating a transfer moves nothing. Dispatch takes the full approved
 * quantities out of the source balances ("transfer_out") into transit; each
 * receipt puts quantities into the destination balances ("transfer_in") at
 * the dispatch cost. The cost pool is untouched by both, so a transfer can
 * neither create nor destroy stock or value. Closing short writes the
 * outstanding quantity off ("transfer_loss", leaves the pool).
 */
final class ManageStockTransfers
{
    public function __construct(
        private readonly StockLedger $ledger,
        private readonly DocumentNumberGenerator $numbers,
        private readonly AuditLogger $audit,
    ) {}

    public function create(OrganizationMember $actor, Warehouse $source, Warehouse $destination, string $transactionDate, ?string $notes): StockTransfer
    {
        return DB::transaction(function () use ($actor, $source, $destination, $transactionDate, $notes): StockTransfer {
            foreach (['source_warehouse_id' => $source, 'destination_warehouse_id' => $destination] as $field => $warehouse) {
                if (! $warehouse->is_active) {
                    throw ValidationException::withMessages([$field => 'Choose an active warehouse.']);
                }
            }
            BusinessDates::assertNotFuture($source->organization_id, $transactionDate);

            $transfer = new StockTransfer(['transaction_date' => $transactionDate, 'notes' => $notes]);
            $transfer->organization_id = $source->organization_id;
            $transfer->source_warehouse_id = $source->id;
            $transfer->destination_warehouse_id = $destination->id;
            $transfer->status = StockTransferStatus::Draft;
            $transfer->created_by = (int) $actor->getAuthIdentifier();
            $transfer->number = $this->numbers->next(Organization::query()->findOrFail($source->organization_id), DocumentType::StockTransfer);
            $transfer->save();

            $this->audit->record('stock_transfer.created', 'inventory', $transfer, [], [
                'number' => $transfer->number,
                'source' => $source->code,
                'destination' => $destination->code,
                'transaction_date' => $transactionDate,
                'notes' => $notes,
            ]);

            return $transfer;
        });
    }

    public function update(StockTransfer $transfer, string $transactionDate, ?string $notes): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $transactionDate, $notes): StockTransfer {
            $transfer = $this->lockEditable($transfer);
            BusinessDates::assertNotFuture($transfer->organization_id, $transactionDate);
            $transfer->fill(['transaction_date' => $transactionDate, 'notes' => $notes])->save();
            $this->audit->recordUpdate('stock_transfer.updated', 'inventory', $transfer);

            return $transfer;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function addLine(StockTransfer $transfer, array $validated): StockTransferLine
    {
        return DB::transaction(function () use ($transfer, $validated): StockTransferLine {
            $transfer = $this->lockEditable($transfer);
            $line = new StockTransferLine;
            $line->stock_transfer_id = $transfer->id;
            $this->applyLine($transfer, $line, $validated);
            $line->save();

            $this->audit->record('stock_transfer.line_added', 'inventory', $transfer, [], $this->snapshot($line));

            return $line;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateLine(StockTransfer $transfer, StockTransferLine $line, array $validated): StockTransferLine
    {
        return DB::transaction(function () use ($transfer, $line, $validated): StockTransferLine {
            $transfer = $this->lockEditable($transfer);
            $line = StockTransferLine::query()->lockForUpdate()->findOrFail($line->id);
            $before = $this->snapshot($line);
            $this->applyLine($transfer, $line, $validated);
            $line->save();

            $this->audit->record('stock_transfer.line_updated', 'inventory', $transfer, $before, $this->snapshot($line));

            return $line;
        });
    }

    public function removeLine(StockTransfer $transfer, StockTransferLine $line): void
    {
        DB::transaction(function () use ($transfer, $line): void {
            $transfer = $this->lockEditable($transfer);
            $line = StockTransferLine::query()->lockForUpdate()->findOrFail($line->id);
            $before = $this->snapshot($line);
            $line->delete();

            $this->audit->record('stock_transfer.line_removed', 'inventory', $transfer, $before, []);
        });
    }

    public function submit(OrganizationMember $actor, StockTransfer $transfer): StockTransfer
    {
        return $this->transition($transfer, StockTransferStatus::Submitted, 'stock_transfer.submitted', function (StockTransfer $transfer) use ($actor): void {
            if (! $transfer->lines()->exists()) {
                throw new BusinessRuleViolation('Add at least one line before submitting.', 'TRANSFER_EMPTY');
            }
            $transfer->status_reason = null;
            $transfer->submitted_by = (int) $actor->getAuthIdentifier();
            $transfer->submitted_at = now();
        });
    }

    public function approve(OrganizationMember $actor, StockTransfer $transfer): StockTransfer
    {
        return $this->transition($transfer, StockTransferStatus::Approved, 'stock_transfer.approved', function (StockTransfer $transfer) use ($actor): void {
            $transfer->approved_by = (int) $actor->getAuthIdentifier();
            $transfer->approved_at = now();
        });
    }

    public function reject(OrganizationMember $actor, StockTransfer $transfer, string $reason): StockTransfer
    {
        return $this->transition($transfer, StockTransferStatus::Rejected, 'stock_transfer.rejected', function (StockTransfer $transfer) use ($actor, $reason): void {
            $transfer->status_reason = $reason;
            $transfer->rejected_by = (int) $actor->getAuthIdentifier();
            $transfer->rejected_at = now();
        }, ['reason' => $reason]);
    }

    public function cancel(OrganizationMember $actor, StockTransfer $transfer, ?string $reason): StockTransfer
    {
        return $this->transition($transfer, StockTransferStatus::Cancelled, 'stock_transfer.cancelled', function (StockTransfer $transfer) use ($actor, $reason): void {
            $transfer->status_reason = $reason;
            $transfer->cancelled_by = (int) $actor->getAuthIdentifier();
            $transfer->cancelled_at = now();
        }, ['reason' => $reason]);
    }

    /**
     * Sends the full approved quantities: source balances go down, the stock
     * is in transit until received.
     */
    public function dispatch(OrganizationMember $actor, StockTransfer $transfer): StockTransfer
    {
        return DB::transaction(function () use ($actor, $transfer): StockTransfer {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            if ($transfer->status->isInTransit() || $transfer->status === StockTransferStatus::Received || $transfer->status === StockTransferStatus::ClosedShort) {
                throw new BusinessRuleViolation('This transfer has already been dispatched.', 'TRANSFER_ALREADY_DISPATCHED');
            }
            $transfer->status->assertCanTransitionTo(StockTransferStatus::Dispatched);

            $destination = Warehouse::query()->findOrFail($transfer->destination_warehouse_id);
            if (! $destination->is_active) {
                throw new BusinessRuleViolation("Destination warehouse {$destination->code} is inactive; the stock could not be received.", 'MASTER_DATA_INACTIVE');
            }

            $lines = $transfer->lines()->orderBy('id')->get();
            $movements = [];
            foreach ($lines as $index => $line) {
                $movements[] = new MovementInstruction(
                    type: MovementType::TransferOut,
                    productId: $line->product_id,
                    warehouseId: $transfer->source_warehouse_id,
                    locationId: $line->source_location_id,
                    quantity: BigDecimal::of($line->quantity),
                    sourceLineUlid: $line->ulid,
                    field: "lines.{$index}",
                );
            }

            $actorId = (int) $actor->getAuthIdentifier();
            $posting = $this->ledger->post(new PostingInstruction(
                organizationId: $transfer->organization_id,
                warehouseId: $transfer->source_warehouse_id,
                type: PostingType::TransferDispatch,
                source: $transfer,
                referenceNumber: $transfer->number,
                transactionDate: BusinessDates::today($transfer->organization_id),
                postedBy: $actorId,
                movements: $movements,
                notes: $transfer->notes,
            ));

            $costs = StockMovement::query()->where('stock_posting_id', $posting->id)->pluck('unit_cost', 'source_line_ulid');
            foreach ($lines as $line) {
                $line->dispatched_quantity = $line->quantity;
                $line->dispatch_unit_cost = (string) $costs[$line->ulid];
                $line->save();
            }

            $transfer->status = StockTransferStatus::Dispatched;
            $transfer->dispatched_by = $actorId;
            $transfer->dispatched_at = now();
            $transfer->dispatch_posting_id = $posting->id;
            $transfer->save();

            $this->audit->recordUpdate('stock_transfer.dispatched', 'inventory', $transfer, ['posting' => $posting->ulid, 'lines' => $lines->count()]);

            return $transfer;
        }, attempts: 3);
    }

    /**
     * Confirms (part of) the outstanding quantities at the destination.
     *
     * @param  list<array{line_id: string, quantity: string}>  $received
     */
    public function receive(OrganizationMember $actor, StockTransfer $transfer, array $received, ?string $notes): StockTransferReceipt
    {
        return DB::transaction(function () use ($actor, $transfer, $received, $notes): StockTransferReceipt {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            if (! $transfer->status->isInTransit()) {
                throw new BusinessRuleViolation('Only a dispatched transfer with outstanding quantities can be received.', 'INVALID_STATE_TRANSITION');
            }

            $lines = $transfer->lines()->lockForUpdate()->get()->keyBy('ulid');
            $quantities = [];
            foreach ($received as $index => $row) {
                /** @var StockTransferLine|null $line */
                $line = $lines->get($row['line_id']);
                if ($line === null) {
                    throw ValidationException::withMessages(["lines.{$index}.line_id" => 'This line does not belong to the transfer.']);
                }
                if (isset($quantities[$line->id])) {
                    throw ValidationException::withMessages(["lines.{$index}.line_id" => 'Each line can appear only once per receipt.']);
                }
                $quantity = BigDecimal::of($row['quantity']);
                if (! $quantity->isPositive()) {
                    throw ValidationException::withMessages(["lines.{$index}.quantity" => 'The quantity must be greater than zero.']);
                }
                if ($quantity->isGreaterThan($line->outstandingQuantity())) {
                    throw new BusinessRuleViolation(
                        'More than the outstanding quantity cannot be received.',
                        'TRANSFER_OVER_RECEIPT',
                        ["lines.{$index}.quantity" => ["At most {$line->outstandingQuantity()->strippedOfTrailingZeros()} is outstanding."]],
                    );
                }
                $quantities[$line->id] = [$line, $quantity, $index];
            }

            $sequence = (int) StockTransferReceipt::query()->where('stock_transfer_id', $transfer->id)->max('sequence') + 1;
            $actorId = (int) $actor->getAuthIdentifier();
            $today = BusinessDates::today($transfer->organization_id);

            $receipt = new StockTransferReceipt(['notes' => $notes]);
            $receipt->organization_id = $transfer->organization_id;
            $receipt->stock_transfer_id = $transfer->id;
            $receipt->sequence = $sequence;
            $receipt->reference_number = "{$transfer->number}-R{$sequence}";
            $receipt->transaction_date = Carbon::parse($today);
            $receipt->received_by = $actorId;
            $receipt->received_at = now();
            $receipt->save();

            $movements = [];
            foreach ($quantities as [$line, $quantity, $index]) {
                $movements[] = new MovementInstruction(
                    type: MovementType::TransferIn,
                    productId: $line->product_id,
                    warehouseId: $transfer->destination_warehouse_id,
                    locationId: $line->destination_location_id,
                    quantity: $quantity,
                    unitCost: BigDecimal::of((string) $line->dispatch_unit_cost),
                    sourceLineUlid: $line->ulid,
                    field: "lines.{$index}",
                );
            }

            $posting = $this->ledger->post(new PostingInstruction(
                organizationId: $transfer->organization_id,
                warehouseId: $transfer->destination_warehouse_id,
                type: PostingType::TransferReceipt,
                source: $receipt,
                referenceNumber: $receipt->reference_number,
                transactionDate: $today,
                postedBy: $actorId,
                movements: $movements,
                notes: $notes,
            ));

            foreach ($quantities as [$line, $quantity]) {
                $receiptLine = new StockTransferReceiptLine;
                $receiptLine->stock_transfer_receipt_id = $receipt->id;
                $receiptLine->stock_transfer_line_id = $line->id;
                $receiptLine->quantity = (string) $quantity->toScale(4);
                $receiptLine->save();

                $line->received_quantity = (string) BigDecimal::of($line->received_quantity)->plus($quantity)->toScale(4);
                $line->save();
            }

            $receipt->stock_posting_id = $posting->id;
            $receipt->save();

            $complete = $lines->every(fn (StockTransferLine $line) => $line->outstandingQuantity()->isZero());
            $target = $complete ? StockTransferStatus::Received : StockTransferStatus::PartiallyReceived;
            $transfer->status->assertCanTransitionTo($target);
            $transfer->status = $target;
            if ($complete) {
                $transfer->completed_at = now();
            }
            $transfer->save();

            $this->audit->recordUpdate('stock_transfer.received', 'inventory', $transfer, [
                'receipt' => $receipt->reference_number,
                'posting' => $posting->ulid,
                'lines' => count($quantities),
                'complete' => $complete,
            ]);

            return $receipt;
        }, attempts: 3);
    }

    /**
     * Writes off whatever is still in transit (decision B11) and closes the
     * transfer. The shortage leaves the cost pool at the dispatch cost.
     */
    public function closeShort(OrganizationMember $actor, StockTransfer $transfer, string $reason): StockTransfer
    {
        return DB::transaction(function () use ($actor, $transfer, $reason): StockTransfer {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            $transfer->status->assertCanTransitionTo(StockTransferStatus::ClosedShort);

            $lines = $transfer->lines()->lockForUpdate()->orderBy('id')->get()
                ->filter(fn (StockTransferLine $line) => $line->outstandingQuantity()->isPositive())->values();
            if ($lines->isEmpty()) {
                throw new BusinessRuleViolation('Nothing is outstanding on this transfer.', 'INVALID_STATE_TRANSITION');
            }

            $movements = [];
            foreach ($lines as $index => $line) {
                $movements[] = new MovementInstruction(
                    type: MovementType::TransferLoss,
                    productId: $line->product_id,
                    warehouseId: $transfer->source_warehouse_id,
                    locationId: $line->source_location_id,
                    quantity: $line->outstandingQuantity(),
                    unitCost: BigDecimal::of((string) $line->dispatch_unit_cost),
                    sourceLineUlid: $line->ulid,
                    field: "lines.{$index}",
                );
            }

            $actorId = (int) $actor->getAuthIdentifier();
            $posting = $this->ledger->post(new PostingInstruction(
                organizationId: $transfer->organization_id,
                warehouseId: $transfer->source_warehouse_id,
                type: PostingType::TransferLoss,
                source: $transfer,
                referenceNumber: $transfer->number,
                transactionDate: BusinessDates::today($transfer->organization_id),
                postedBy: $actorId,
                movements: $movements,
                notes: mb_substr("Closed short: {$reason}", 0, 500),
            ));

            foreach ($lines as $line) {
                $line->lost_quantity = (string) BigDecimal::of($line->lost_quantity)->plus($line->outstandingQuantity())->toScale(4);
                $line->save();
            }

            $transfer->status = StockTransferStatus::ClosedShort;
            $transfer->status_reason = $reason;
            $transfer->closed_by = $actorId;
            $transfer->closed_at = now();
            $transfer->completed_at = now();
            $transfer->loss_posting_id = $posting->id;
            $transfer->save();

            $this->audit->recordUpdate('stock_transfer.closed_short', 'inventory', $transfer, ['reason' => $reason, 'posting' => $posting->ulid]);

            return $transfer;
        }, attempts: 3);
    }

    /**
     * @param  callable(StockTransfer): void  $apply
     * @param  array<string, mixed>  $metadata
     */
    private function transition(StockTransfer $transfer, StockTransferStatus $target, string $event, callable $apply, array $metadata = []): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $target, $event, $apply, $metadata): StockTransfer {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            $transfer->status->assertCanTransitionTo($target);
            $apply($transfer);
            $transfer->status = $target;
            $transfer->save();

            $this->audit->recordUpdate($event, 'inventory', $transfer, $metadata);

            return $transfer;
        });
    }

    private function lockEditable(StockTransfer $transfer): StockTransfer
    {
        $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
        if (! $transfer->status->isEditable()) {
            throw new BusinessRuleViolation('Only draft or rejected transfers can be changed.', 'TRANSFER_LOCKED');
        }

        return $transfer;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function applyLine(StockTransfer $transfer, StockTransferLine $line, array $validated): void
    {
        $product = Product::query()->with('unit')
            ->where('organization_id', $transfer->organization_id)
            ->where('ulid', (string) $validated['product_id'])
            ->first();
        if ($product === null) {
            throw ValidationException::withMessages(['product_id' => 'The selected product does not exist.']);
        }
        if (! $product->is_active) {
            throw ValidationException::withMessages(['product_id' => 'The selected product is inactive.']);
        }

        $sourceLocationId = $this->location($transfer->source_warehouse_id, $validated['source_location_id'] ?? null, 'source_location_id', false);
        $destinationLocationId = $this->location($transfer->destination_warehouse_id, $validated['destination_location_id'] ?? null, 'destination_location_id', true);

        if ($transfer->source_warehouse_id === $transfer->destination_warehouse_id && $sourceLocationId === $destinationLocationId) {
            throw new BusinessRuleViolation('Within one warehouse, the destination location must differ from the source location.', 'TRANSFER_SAME_LOCATION', [
                'destination_location_id' => ['Choose a different location.'],
            ]);
        }

        $quantity = BigDecimal::of((string) $validated['quantity']);
        if (! $quantity->isPositive()) {
            throw ValidationException::withMessages(['quantity' => 'The quantity must be greater than zero.']);
        }
        if (! $product->unit->allows_decimal && $quantity->getFractionalPart()->isZero() === false) {
            throw ValidationException::withMessages(['quantity' => "Quantities in {$product->unit->name} must be whole numbers."]);
        }

        $duplicate = StockTransferLine::query()
            ->where('stock_transfer_id', $transfer->id)
            ->where('product_id', $product->id)
            ->when($sourceLocationId === null, fn ($query) => $query->whereNull('source_location_id'), fn ($query) => $query->where('source_location_id', $sourceLocationId))
            ->when($destinationLocationId === null, fn ($query) => $query->whereNull('destination_location_id'), fn ($query) => $query->where('destination_location_id', $destinationLocationId))
            ->when($line->exists, fn ($query) => $query->whereKeyNot($line->id))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['product_id' => 'This product is already listed for these locations. Edit the existing line instead.']);
        }

        $line->product_id = $product->id;
        $line->source_location_id = $sourceLocationId;
        $line->destination_location_id = $destinationLocationId;
        $line->quantity = (string) $quantity->toScale(4);
        $line->currency_code = (string) Organization::query()->whereKey($transfer->organization_id)->value('base_currency');
        $line->notes = $validated['notes'] ?? null;
    }

    private function location(int $warehouseId, mixed $ulid, string $field, bool $mustBeActive): ?int
    {
        if (empty($ulid)) {
            return null;
        }

        $location = WarehouseLocation::query()->where('warehouse_id', $warehouseId)->where('ulid', (string) $ulid)->first();
        if ($location === null || ($mustBeActive && ! $location->is_active)) {
            throw ValidationException::withMessages([$field => 'Choose an active location of that warehouse.']);
        }

        return $location->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(StockTransferLine $line): array
    {
        return [
            'line' => $line->ulid,
            'product_id' => $line->product_id,
            'source_location_id' => $line->source_location_id,
            'destination_location_id' => $line->destination_location_id,
            'quantity' => $line->quantity,
            'notes' => $line->notes,
        ];
    }
}
