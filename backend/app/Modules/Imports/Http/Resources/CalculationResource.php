<?php

namespace App\Modules\Imports\Http\Resources;

use App\Modules\Imports\Models\ImportLandedCostCalculation;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Purchasing\Http\Resources\PurchasingJson;
use App\Modules\Shared\Http\Resources\ApiResource;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;

/**
 * @mixin ImportLandedCostCalculation
 */
class CalculationResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array{blockers: list<array<string, string>>, warnings: list<array<string, string>>}|null $readiness */
        $readiness = $this->resource->getAttributes()['readiness'] ?? null;

        return [
            'id' => $this->ulid,
            'number' => $this->number,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            /** @var array{id: string, number: string, name: string, status: string}|null */
            'shipment' => $this->whenLoaded('shipment', fn () => ['id' => $this->shipment->ulid, 'number' => $this->shipment->number, 'name' => $this->shipment->name, 'status' => $this->shipment->status->value]),
            'currency_code' => $this->currency_code,
            'purchase_total' => $this->purchase_total,
            'capitalized_total' => $this->capitalized_total,
            'excluded_total' => $this->excluded_total,
            'rounding_total' => $this->rounding_total,
            'posted_total' => $this->posted_total,
            'unabsorbed_total' => $this->unabsorbed_total,
            'total_landed_cost' => (string) BigDecimal::of($this->purchase_total)->plus($this->capitalized_total)->toScale(4),
            'warnings' => $this->warnings ?? [],
            'blockers' => $readiness['blockers'] ?? null,
            'live_warnings' => $readiness['warnings'] ?? null,
            /** @var list<array<string, mixed>> */
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn ($line) => [
                'item_id' => $line->item->ulid,
                'line_no' => $line->item->line_no,
                'product' => ['id' => $line->product->ulid, 'part_number' => $line->product->part_number, 'description' => $line->item->description],
                'quantity' => $line->quantity,
                'purchase_cost' => $line->purchase_cost,
                'allocated_freight' => $line->allocated_freight,
                'allocated_customs' => $line->allocated_customs,
                'allocated_insurance' => $line->allocated_insurance,
                'allocated_other' => $line->allocated_other,
                'allocated_total' => $line->allocated_total,
                'excluded_total' => $line->excluded_total,
                'total_landed_cost' => $line->total_landed_cost,
                'landed_unit_cost' => $line->landed_unit_cost,
                'purchase_unit_cost' => CostCalculator::unitCost(BigDecimal::of($line->purchase_cost), BigDecimal::of($line->quantity))->__toString(),
                'received_quantity' => $line->received_quantity,
                'posted_value' => $line->posted_value,
                'unabsorbed_value' => $line->unabsorbed_value,
            ])->values()->all()),
            /** @var list<array<string, mixed>> */
            'allocations' => $this->whenLoaded('allocations', fn () => $this->allocations->map(fn ($a) => [
                'cost_id' => $a->cost->ulid,
                'cost' => $a->cost->description,
                'item_id' => $a->item->ulid,
                'part_number' => $a->item->part_number,
                'method' => $a->method->value,
                'basis_value' => $a->basis_value,
                'amount' => $a->amount,
                'rounding_adjustment' => $a->rounding_adjustment,
                'capitalized' => $a->capitalized,
            ])->values()->all()),
            /** Inputs as they were when the figures were calculated (rates, methods, charges). */
            'snapshot' => $this->snapshot,
            /** @var list<array<string, mixed>> */
            'postings' => $this->whenLoaded('postings', fn () => $this->postings->map(fn ($p) => [
                'id' => $p->ulid,
                'kind' => $p->kind,
                'number' => $p->number,
                'total_value' => $p->total_value,
                'unabsorbed_value' => $p->unabsorbed_value,
                'reason' => $p->reason,
                'stock_posting' => $p->posting === null ? null : ['id' => $p->posting->ulid, 'reference_number' => $p->posting->reference_number],
                'created_at' => $p->created_at->toIso8601String(),
            ])->values()->all()),
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => PurchasingJson::user($this->creator)),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => PurchasingJson::user($this->approver)),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'posted_at' => $this->posted_at?->toIso8601String(),
            'reversed_at' => $this->reversed_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
