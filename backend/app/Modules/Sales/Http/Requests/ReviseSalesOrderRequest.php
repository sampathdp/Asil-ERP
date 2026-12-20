<?php

namespace App\Modules\Sales\Http\Requests;

use App\Modules\Shared\Support\Amounts;
use Illuminate\Foundation\Http\FormRequest;

class ReviseSalesOrderRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'credit_override_reason' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            /** Existing line (public id) to change; omit for a new line. */
            'lines.*.id' => ['nullable', 'string', 'size:26'],
            'lines.*.product_id' => ['required_without:lines.*.id', 'nullable', 'string', 'size:26'],
            'lines.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.unit_price' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.override_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
