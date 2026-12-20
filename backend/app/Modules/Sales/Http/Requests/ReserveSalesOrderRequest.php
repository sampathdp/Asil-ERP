<?php

namespace App\Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReserveSalesOrderRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Reserve only these lines (public ids); omit for all. */
            'line_ids' => ['nullable', 'array', 'max:200'],
            'line_ids.*' => ['string', 'size:26'],
        ];
    }
}
