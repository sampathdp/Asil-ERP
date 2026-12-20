<?php

namespace App\Modules\Purchasing\Http\Requests;

use App\Modules\Shared\Support\Amounts;
use Illuminate\Foundation\Http\FormRequest;

class AllocatePaymentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'allocations' => ['required', 'array', 'min:1', 'max:50'],
            'allocations.*.invoice_id' => ['required', 'string', 'size:26'],
            'allocations.*.amount' => ['required', 'string', 'regex:'.Amounts::REGEX],
        ];
    }
}
