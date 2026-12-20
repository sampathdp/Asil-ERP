<?php

namespace App\Modules\Sales\Http\Requests;

use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

class CreateSalesInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->user()?->can(P::INVOICES_CREATE)) {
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
            'sales_order_id' => ['required', 'string', 'size:26'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            /** Public id of a line of a POSTED dispatch. */
            'lines.*.dispatch_line_id' => ['required', 'string', 'size:26'],
            /** At most what is dispatched and not yet invoiced on that line. */
            'lines.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
        ];
    }
}
