<?php

namespace App\Modules\Inventory\Http\Requests;

use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SaveStockTransferLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        $transfer = $this->route('stock_transfer');
        if ($transfer instanceof StockTransfer) {
            Gate::authorize('prepare', $transfer);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Public id of an active product. */
            'product_id' => ['required', 'string', 'size:26'],
            /** Location in the source warehouse (optional). */
            'source_location_id' => ['nullable', 'string', 'size:26'],
            /** Active location in the destination warehouse (optional). */
            'destination_location_id' => ['nullable', 'string', 'size:26'],
            /** Decimal string > 0, up to 4 decimals; whole numbers for units without decimals. */
            'quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['quantity.regex' => 'Enter a quantity with at most 4 decimal places.'];
    }
}
