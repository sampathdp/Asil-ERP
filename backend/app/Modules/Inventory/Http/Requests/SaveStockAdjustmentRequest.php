<?php

namespace App\Modules\Inventory\Http\Requests;

use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\Models\StockAdjustment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveStockAdjustmentRequest extends FormRequest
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
        $creating = ! $this->route('stock_adjustment') instanceof StockAdjustment;

        return [
            /** Public id of an active warehouse (create only; fixed afterwards). */
            'warehouse_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            /** Business date YYYY-MM-DD, not in the future. */
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', Rule::enum(AdjustmentReason::class)],
            /** Required when the reason is "other". */
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
