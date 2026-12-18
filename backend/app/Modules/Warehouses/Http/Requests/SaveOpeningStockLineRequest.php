<?php

namespace App\Modules\Warehouses\Http\Requests;

use App\Modules\Shared\Support\Amounts;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SaveOpeningStockLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        $batch = $this->route('opening_stock_batch');
        if ($batch instanceof OpeningStockBatch) {
            Gate::authorize('prepare', $batch);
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
            /** Public id of an active location of the batch's warehouse (optional). */
            'location_id' => ['nullable', 'string', 'size:26'],
            /** Decimal string, up to 4 decimals; whole numbers for units without decimals. */
            'quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            /** Optional cost per unit in the base currency (decimal string). */
            'unit_cost' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'quantity.regex' => 'Enter a quantity with at most 4 decimal places.',
            'unit_cost.regex' => Amounts::MESSAGE,
        ];
    }
}
