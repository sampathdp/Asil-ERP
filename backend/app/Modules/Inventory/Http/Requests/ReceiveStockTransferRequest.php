<?php

namespace App\Modules\Inventory\Http\Requests;

use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ReceiveStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        $transfer = $this->route('stock_transfer');
        if ($transfer instanceof StockTransfer) {
            Gate::authorize('receive', $transfer);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Quantities received now; lines not listed stay outstanding. */
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            /** Public id of a transfer line. */
            'lines.*.line_id' => ['required', 'string', 'size:26'],
            /** Decimal string > 0, at most the outstanding quantity. */
            'lines.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return list<array{line_id: string, quantity: string}>
     */
    public function receivedLines(): array
    {
        /** @var list<array{line_id: string, quantity: string}> $lines */
        $lines = array_values(array_map(fn (array $line) => [
            'line_id' => (string) $line['line_id'],
            'quantity' => (string) $line['quantity'],
        ], (array) $this->validated('lines')));

        return $lines;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['lines.*.quantity.regex' => 'Enter a quantity with at most 4 decimal places.'];
    }
}
