<?php

namespace App\Modules\Purchasing\Http\Requests;

use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SaveGoodsReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        $note = $this->route('goods_received_note');
        if ($note instanceof GoodsReceivedNote) {
            Gate::authorize('update', $note);
        } elseif (! $this->user()?->can(P::GRN_CREATE)) {
            throw new AuthorizationException;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = ! $this->route('goods_received_note') instanceof GoodsReceivedNote;
        $qty = ['nullable', 'string', 'regex:'.Amounts::REGEX];

        return [
            /** Public id of an approved purchase order (create only). */
            'purchase_order_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            /** Receiving warehouse; defaults to the order's warehouse. */
            'warehouse_id' => ['nullable', 'string', 'size:26'],
            'warehouse_location_id' => ['nullable', 'string', 'size:26'],
            'delivery_note_reference' => ['nullable', 'string', 'max:100'],
            'received_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.purchase_order_line_id' => ['required', 'string', 'size:26'],
            'lines.*.warehouse_location_id' => ['nullable', 'string', 'size:26'],
            /** Accepted into stock when the receipt is posted. */
            'lines.*.quantity_accepted' => $qty,
            'lines.*.quantity_rejected' => $qty,
            'lines.*.quantity_damaged' => $qty,
            /** Counted but not yet inspected; blocks posting. */
            'lines.*.quantity_pending_inspection' => $qty,
            'lines.*.inspection_notes' => ['nullable', 'string', 'max:500'],
            /** What happens to rejected quantity (a note; supplier returns are a later stage). */
            'lines.*.rejection_disposition' => ['nullable', 'string', 'max:500'],
        ];
    }
}
