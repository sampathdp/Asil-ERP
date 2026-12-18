<?php

namespace App\Modules\Inventory\Http\Requests;

use App\Modules\Inventory\Enums\AdjustmentDirection;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveStockAdjustmentLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        $adjustment = $this->route('stock_adjustment');
        if ($adjustment instanceof StockAdjustment) {
            Gate::authorize('prepare', $adjustment);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Public id of a product (active for increases). */
            'product_id' => ['required', 'string', 'size:26'],
            /** Public id of a location of the adjustment's warehouse (optional). */
            'location_id' => ['nullable', 'string', 'size:26'],
            'direction' => ['required', Rule::enum(AdjustmentDirection::class)],
            /** Decimal string > 0, up to 4 decimals; whole numbers for units without decimals. */
            'quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            /**
             * Increases only: cost per unit used when the product has no stock at
             * all at approval time (otherwise the average cost applies).
             */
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
