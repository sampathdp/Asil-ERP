<?php

namespace App\Modules\Warehouses\Http\Requests;

use App\Modules\Warehouses\Models\OpeningStockBatch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Create (POST, with warehouse_id) or update (PUT) a draft batch header.
 */
class SaveOpeningStockBatchRequest extends FormRequest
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
        $rules = [
            /** Date the counted quantities refer to, YYYY-MM-DD. */
            'as_of_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];

        if (! $this->route('opening_stock_batch') instanceof OpeningStockBatch) {
            /** Public id of the warehouse. */
            $rules['warehouse_id'] = ['required', 'string', 'size:26'];
        }

        return $rules;
    }
}
