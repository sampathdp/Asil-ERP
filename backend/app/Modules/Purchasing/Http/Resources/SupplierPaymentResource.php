<?php

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\PurchasingPermissions;
use App\Modules\Purchasing\Services\PaymentMasking;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * Bank account and cheque numbers are masked unless the caller holds
 * supplier_payments.view_bank_details; amounts need purchasing.view_prices.
 *
 * @mixin SupplierPayment
 */
class SupplierPaymentResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $c = $this->currency_code;
        $bank = (bool) $request->user()?->can(PurchasingPermissions::PAYMENTS_VIEW_BANK);

        return [
            'id' => $this->ulid,
            'number' => $this->number,
            /** @var array{id: string, code: string, name: string} */
            'supplier' => $this->whenLoaded('supplier', fn () => PurchasingJson::supplier($this->supplier)),
            'payment_date' => $this->payment_date->toDateString(),
            'currency_code' => $c,
            /** @var array{amount: string, currency: string}|null */
            'amount' => PurchasingJson::money($request, $this->amount, $c),
            /** @var array{amount: string, currency: string}|null */
            'allocated_amount' => PurchasingJson::money($request, $this->allocated_amount, $c),
            /** @var array{amount: string, currency: string}|null Advance: not yet allocated to an invoice. */
            'unallocated_amount' => PurchasingJson::money($request, (string) $this->unallocated(), $c),
            'method' => $this->method,
            'method_label' => $this->method->label(),
            'bank_account_reference' => $bank ? $this->bank_account_reference : PaymentMasking::mask($this->bank_account_reference),
            'transaction_reference' => $bank ? $this->transaction_reference : null,
            'cheque_number' => $bank ? $this->cheque_number : PaymentMasking::mask($this->cheque_number),
            'cheque_date' => $this->cheque_date?->toDateString(),
            'cheque_status' => $this->cheque_status,
            'cheque_status_reason' => $this->cheque_status_reason,
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            'allocations' => $this->whenLoaded('allocations', fn () => $this->allocations->map(fn ($a) => [
                'id' => $a->ulid,
                'invoice' => ['id' => $a->invoice->ulid, 'internal_reference' => $a->invoice->internal_reference, 'invoice_number' => $a->invoice->invoice_number],
                'amount' => PurchasingJson::money($request, $a->amount, $c),
                'status' => $a->status,
                'applied_at' => $a->applied_at?->toIso8601String(),
                'released_at' => $a->released_at?->toIso8601String(),
                'release_reason' => $a->release_reason,
            ])->all()),
            'ledger_entry_id' => $this->whenLoaded('ledgerEntry', fn () => $this->ledgerEntry?->ulid),
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => PurchasingJson::user($this->creator)),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => PurchasingJson::user($this->approver)),
            'posted_at' => $this->posted_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
