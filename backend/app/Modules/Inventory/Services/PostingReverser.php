<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Data\MovementInstruction;
use App\Modules\Inventory\Data\PostingInstruction;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Reverses a whole posting with opposite movements (decision B12). The
 * original stays untouched; the reversal references it and can exist once
 * (unique key on stock_postings.reverses_posting_id).
 *
 * - An original inbound leaves again at the current average cost, keeping the
 *   cost pool consistent; it needs the stock to still be there.
 * - An original outbound comes back at exactly its original value.
 */
final class PostingReverser
{
    public function __construct(private readonly StockLedger $ledger) {}

    public function reverse(StockPosting $original, Model $source, string $referenceNumber, int $actorId, string $reason): StockPosting
    {
        if (StockPosting::query()->where('reverses_posting_id', $original->id)->exists()) {
            throw new BusinessRuleViolation('This posting has already been reversed.', 'ALREADY_REVERSED');
        }

        $movements = [];
        foreach ($original->movements()->orderBy('id')->get() as $index => $movement) {
            $inbound = $movement->movement_type->isInbound();
            $movements[] = new MovementInstruction(
                type: $inbound ? MovementType::ReversalOut : MovementType::ReversalIn,
                productId: $movement->product_id,
                warehouseId: $movement->warehouse_id,
                locationId: $movement->warehouse_location_id,
                quantity: BigDecimal::of($inbound ? $movement->quantity_in : $movement->quantity_out),
                totalValue: $inbound ? null : BigDecimal::of($movement->total_value),
                sourceLineUlid: $movement->source_line_ulid,
                reversesMovementId: $movement->id,
                field: "lines.{$index}",
            );
        }

        try {
            return $this->ledger->post(new PostingInstruction(
                organizationId: $original->organization_id,
                warehouseId: $original->warehouse_id,
                type: PostingType::Reversal,
                source: $source,
                referenceNumber: $referenceNumber,
                transactionDate: BusinessDates::today($original->organization_id),
                postedBy: $actorId,
                movements: $movements,
                reversesPostingId: $original->id,
                notes: mb_substr("Reversal of {$original->reference_number}: {$reason}", 0, 500),
            ));
        } catch (BusinessRuleViolation $e) {
            if ($e->errorCode === 'INSUFFICIENT_STOCK') {
                throw new BusinessRuleViolation(
                    'The stock this posting added is no longer there, so it cannot be reversed. '.$e->getMessage(),
                    'REVERSAL_INSUFFICIENT_STOCK',
                    $e->errors,
                );
            }
            throw $e;
        }
    }
}
