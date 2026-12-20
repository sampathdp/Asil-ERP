<?php

namespace App\Modules\Imports\Http\Resources;

use App\Modules\Imports\ImportPermissions as P;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Models\ImportShipmentItem;
use App\Modules\Purchasing\Http\Resources\PurchasingJson;
use App\Modules\Shared\Http\Resources\ApiResource;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;

/**
 * @mixin ImportShipment
 */
class ShipmentResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $financial = (bool) $request->user()?->can(P::SHIPMENTS_VIEW_FINANCIALS);
        $receiving = $this->resource->getAttribute('receiving') ?? [];

        return [
            'id' => $this->ulid,
            'number' => $this->number,
            'name' => $this->name,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            'shipment_type' => $this->shipment_type,
            'shipment_type_label' => $this->shipment_type->label(),
            'shipping_method' => $this->shipping_method,
            'origin_country' => $this->origin_country,
            'origin_port' => $this->origin_port,
            'destination_country' => $this->destination_country,
            'destination_port' => $this->destination_port,
            'booking_date' => $this->booking_date?->toDateString(),
            'dispatch_date' => $this->dispatch_date?->toDateString(),
            'estimated_arrival_date' => $this->estimated_arrival_date?->toDateString(),
            'actual_arrival_date' => $this->actual_arrival_date?->toDateString(),
            'customs_clearance_date' => $this->customs_clearance_date?->toDateString(),
            'freight_forwarder' => $this->freight_forwarder,
            'shipping_agent' => $this->shipping_agent,
            'tracking_reference' => $this->tracking_reference,
            'bill_of_lading_number' => $this->bill_of_lading_number,
            'airway_bill_number' => $this->airway_bill_number,
            'container_number' => $this->container_number,
            'notes' => $this->notes,
            'internal_remarks' => $this->internal_remarks,
            /** @var array{id: string, code: string, name: string} */
            'supplier' => $this->whenLoaded('supplier', fn () => PurchasingJson::supplier($this->supplier)),
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => ['id' => $this->warehouse->ulid, 'code' => $this->warehouse->code, 'name' => $this->warehouse->name]),
            /** @var list<array<string, mixed>> */
            'purchase_orders' => $this->whenLoaded('orderLinks', fn () => $this->orderLinks->map(fn ($link) => [
                'id' => $link->order->ulid,
                'number' => $link->order->number,
                'status' => $link->order->status->value,
                'currency_code' => $link->currency_code,
                'exchange_rate' => $financial ? $link->exchange_rate : null,
                'exchange_rate_id' => $financial ? $link->rate?->ulid : null,
            ])->values()->all()),
            /** @var list<array<string, mixed>> */
            'invoices' => $this->whenLoaded('invoiceLinks', fn () => $financial ? $this->invoiceLinks->map(fn ($link) => [
                'id' => $link->invoice->ulid,
                'internal_reference' => $link->invoice->internal_reference,
                'invoice_number' => $link->invoice->invoice_number,
                'status' => $link->invoice->status->value,
                'currency_code' => $link->currency_code,
                'total' => $link->invoice->total,
                'exchange_rate' => $link->exchange_rate,
                'total_base' => $link->exchange_rate === null ? $link->invoice->total : (string) BigDecimal::of($link->invoice->total)->multipliedBy($link->exchange_rate)->toScale(4, RoundingMode::HalfUp),
            ])->values()->all() : []),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(function (ImportShipmentItem $item) use ($request, $receiving) {
                $item->setAttribute('receiving', $receiving[$item->id] ?? null);

                return (new ShipmentItemResource($item))->toArray($request);
            })->values()->all()),
            /** @var list<array<string, mixed>> */
            'receipts' => $this->whenLoaded('receiptLinks', fn () => $this->receiptLinks->map(fn ($link) => [
                'id' => $link->note->ulid,
                'number' => $link->note->number,
                'status' => $link->note->status->value,
                'received_date' => $link->note->received_date->toDateString(),
                'purchase_order' => $link->note->order->number,
                'posting' => $link->note->relationLoaded('posting') && $link->note->posting !== null ? ['id' => $link->note->posting->ulid, 'reference_number' => $link->note->posting->reference_number] : null,
                'lines' => $link->note->lines->map(fn ($line) => [
                    'part_number' => $line->orderLine->part_number,
                    'purchase_order_line_id' => $line->orderLine->ulid,
                    'quantity_accepted' => $line->quantity_accepted,
                    'quantity_rejected' => $line->quantity_rejected,
                    'quantity_damaged' => $line->quantity_damaged,
                ])->values()->all(),
            ])->values()->all()),
            'item_count' => $this->whenCounted('items'),
            'financials_visible' => $financial,
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => PurchasingJson::user($this->creator)),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => PurchasingJson::user($this->approver)),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
