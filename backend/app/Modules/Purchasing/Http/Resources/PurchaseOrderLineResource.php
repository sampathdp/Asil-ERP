<?php

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin PurchaseOrderLine
 */
class PurchaseOrderLineResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $currency = $this->order->currency_code;

        return [
            'id' => $this->ulid,
            'line_no' => $this->line_no,
            'product_id' => $this->whenLoaded('product', fn () => $this->product->ulid),
            'part_number' => $this->part_number,
            'description' => $this->description,
            'unit_code' => $this->unit_code,
            'quantity_ordered' => $this->quantity_ordered,
            /** Accepted quantity posted to stock. */
            'quantity_received' => $this->quantity_received,
            /** Rejected and damaged quantity (never stock). */
            'quantity_rejected' => $this->quantity_rejected,
            'quantity_invoiced' => $this->quantity_invoiced,
            'quantity_outstanding' => (string) $this->outstanding()->toScale(4),
            /** @var array{amount: string, currency: string}|null */
            'unit_price' => PurchasingJson::money($request, $this->unit_price, $currency),
            /** @var array{amount: string, currency: string}|null */
            'discount_amount' => PurchasingJson::money($request, $this->discount_amount, $currency),
            'tax_rate' => PurchasingJson::pricesVisible($request) ? $this->tax_rate : null,
            'tax_reference' => $this->tax_reference,
            /** @var array{amount: string, currency: string}|null */
            'subtotal' => PurchasingJson::money($request, $this->subtotal, $currency),
            /** @var array{amount: string, currency: string}|null */
            'tax_amount' => PurchasingJson::money($request, $this->tax_amount, $currency),
            /** @var array{amount: string, currency: string}|null */
            'total' => PurchasingJson::money($request, $this->total, $currency),
            'added_in_revision' => $this->revision_no_added,
            'notes' => $this->notes,
        ];
    }
}
