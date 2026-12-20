<?php

namespace App\Modules\CustomerReturns\Http\Requests;

use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

class SaveCustomerReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        $needed = $this->isMethod('POST') ? P::CREATE : P::UPDATE;
        if (! $this->user()?->can($needed)) {
            throw new AuthorizationException;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Public id of the ISSUED sales invoice the goods were sold on. Required when creating. */
            'sales_invoice_id' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'string', 'size:26'],
            'return_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            /** Public id of a line of that invoice. */
            'lines.*.invoice_line_id' => ['required', 'string', 'size:26'],
            /** At most what is invoiced and not already held by another return. */
            'lines.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.reason_id' => ['required', 'string', 'size:26'],
            'lines.*.condition_notes' => ['nullable', 'string', 'max:500'],
            'lines.*.warranty_claim' => ['sometimes', 'boolean'],
        ];
    }
}
