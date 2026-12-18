<?php

namespace App\Modules\Inventory\Http\Requests;

use App\Modules\Inventory\Models\StockTransfer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SaveStockTransferRequest extends FormRequest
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
        $creating = ! $this->route('stock_transfer') instanceof StockTransfer;

        return [
            /** Public id of the sending warehouse (create only). */
            'source_warehouse_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            /** Public id of the receiving warehouse (create only); may equal the source for a move between locations. */
            'destination_warehouse_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            /** Requested date YYYY-MM-DD, not in the future. */
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
