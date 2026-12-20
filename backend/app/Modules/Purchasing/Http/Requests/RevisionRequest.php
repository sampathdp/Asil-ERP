<?php

namespace App\Modules\Purchasing\Http\Requests;

use App\Modules\Shared\Support\Amounts;
use Illuminate\Foundation\Http\FormRequest;

class RevisionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'header' => ['nullable', 'array'],
            'header.expected_delivery_date' => ['nullable', 'date_format:Y-m-d'],
            'header.supplier_reference' => ['nullable', 'string', 'max:100'],
            'header.internal_reference' => ['nullable', 'string', 'max:100'],
            'header.notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['nullable', 'array', 'max:200'],
            /** Existing line (public id) to change or remove. */
            'lines.*.line_id' => ['nullable', 'string', 'size:26'],
            /** New line: public product id (when line_id is absent). */
            'lines.*.product_id' => ['nullable', 'string', 'size:26'],
            'lines.*.remove' => ['nullable', 'boolean'],
            'lines.*.quantity_ordered' => ['required_without:lines.*.remove', 'nullable', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.unit_price' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.discount_amount' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.tax_rate' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,4})?$/'],
            'lines.*.tax_reference' => ['nullable', 'string', 'max:50'],
            'lines.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
