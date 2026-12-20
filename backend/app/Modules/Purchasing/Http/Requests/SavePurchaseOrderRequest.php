<?php

namespace App\Modules\Purchasing\Http\Requests;

use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SavePurchaseOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('purchase_order');
        if ($order instanceof PurchaseOrder) {
            Gate::authorize('update', $order);
        } elseif (! $this->user()?->can(P::ORDERS_CREATE)) {
            throw new AuthorizationException;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Public id of an active supplier. */
            'supplier_id' => ['required', 'string', 'size:26'],
            /** Public id of an active warehouse. */
            'warehouse_id' => ['required', 'string', 'size:26'],
            'warehouse_location_id' => ['nullable', 'string', 'size:26'],
            /** Business date YYYY-MM-DD, not in the future. */
            'order_date' => ['required', 'date_format:Y-m-d'],
            'expected_delivery_date' => ['nullable', 'date_format:Y-m-d'],
            'supplier_reference' => ['nullable', 'string', 'max:100'],
            'internal_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            /** Public id of an active product. */
            'lines.*.product_id' => ['required', 'string', 'size:26'],
            /** Decimal string, at most 4 decimals. */
            'lines.*.quantity_ordered' => ['required', 'string', 'regex:'.Amounts::REGEX],
            /** Unit price in the supplier terms currency. */
            'lines.*.unit_price' => ['required', 'string', 'regex:'.Amounts::REGEX],
            /** Absolute line discount (not a percentage). */
            'lines.*.discount_amount' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
            /** Tax rate in percent, e.g. 18.0000. */
            'lines.*.tax_rate' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,4})?$/'],
            'lines.*.tax_reference' => ['nullable', 'string', 'max:50'],
            'lines.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
