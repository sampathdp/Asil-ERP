<?php

namespace App\Modules\Sales\Http\Requests;

use App\Modules\Shared\Support\Amounts;
use Illuminate\Foundation\Http\FormRequest;

class ReleaseReservationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            /** Release one line only; omit for the whole order. */
            'line_id' => ['nullable', 'string', 'size:26'],
            /** Release this quantity only (needs line_id); omit for everything outstanding. */
            'quantity' => ['nullable', 'required_with:line_id', 'string', 'regex:'.Amounts::REGEX],
        ];
    }
}
