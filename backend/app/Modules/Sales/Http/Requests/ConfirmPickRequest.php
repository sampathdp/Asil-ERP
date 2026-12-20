<?php

namespace App\Modules\Sales\Http\Requests;

use App\Modules\Shared\Support\Amounts;
use Illuminate\Foundation\Http\FormRequest;

class ConfirmPickRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.id' => ['required', 'string', 'size:26'],
            /** Between 0 and the quantity to pick; the difference is recorded as a shortage. */
            'lines.*.quantity_picked' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
