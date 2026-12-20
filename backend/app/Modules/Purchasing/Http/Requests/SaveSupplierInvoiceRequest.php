<?php

namespace App\Modules\Purchasing\Http\Requests;

use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SaveSupplierInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $invoice = $this->route('supplier_invoice');
        if ($invoice instanceof SupplierInvoice) {
            Gate::authorize('update', $invoice);
        } elseif (! $this->user()?->can(P::INVOICES_CREATE)) {
            throw new AuthorizationException;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $amount = ['nullable', 'string', 'regex:'.Amounts::REGEX];

        return [
            /** Public id of an active supplier. */
            'supplier_id' => ['required', 'string', 'size:26'],
            /** Public id of an approved purchase order of the supplier. */
            'purchase_order_id' => ['nullable', 'string', 'size:26'],
            /** Public ids of posted receipts this invoice bills (receipts of its lines are linked automatically). */
            'goods_received_note_ids' => ['nullable', 'array', 'max:50'],
            'goods_received_note_ids.*' => ['string', 'size:26'],
            /** The supplier's own invoice number (duplicate-protected per supplier). */
            'invoice_number' => ['required', 'string', 'max:100'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'received_date' => ['nullable', 'date_format:Y-m-d'],
            /** Defaults from the supplier terms. */
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'other_charges' => $amount,
            /** Total printed on the supplier's invoice; refused when the lines do not add up to it. */
            'declared_total' => $amount,
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.purchase_order_line_id' => ['nullable', 'string', 'size:26'],
            'lines.*.goods_received_note_line_id' => ['nullable', 'string', 'size:26'],
            'lines.*.product_id' => ['nullable', 'string', 'size:26'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.unit_price' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.discount_amount' => $amount,
            'lines.*.tax_rate' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,4})?$/'],
        ];
    }
}
