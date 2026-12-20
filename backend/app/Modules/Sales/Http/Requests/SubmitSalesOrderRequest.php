<?php

namespace App\Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubmitSalesOrderRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Needs sales_orders.override_credit; used only when the credit check refuses. */
            'credit_override_reason' => ['nullable', 'string', 'min:3', 'max:500'],
        ];
    }
}
