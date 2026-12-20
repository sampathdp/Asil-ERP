<?php

namespace App\Modules\Sales\Http\Requests;

use App\Modules\Sales\Enums\PaymentTerms;
use App\Modules\Sales\Enums\SalesChannel;
use App\Modules\Sales\Models\SalesQuotation;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveSalesQuotationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $quotation = $this->route('sales_quotation');
        if ($quotation instanceof SalesQuotation) {
            Gate::authorize('update', $quotation);
        } elseif (! $this->user()?->can(P::QUOTATIONS_CREATE)) {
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
            'customer_id' => ['required', 'string', 'size:26'],
            'warehouse_id' => ['required', 'string', 'size:26'],
            'sales_channel' => ['required', Rule::enum(SalesChannel::class)],
            'payment_terms' => ['required', Rule::enum(PaymentTerms::class)],
            'quotation_date' => ['required', 'date_format:Y-m-d'],
            /** Defaults to the organisation's quotation validity (days) after the quotation date. */
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'terms' => ['nullable', 'string', 'max:4000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'string', 'size:26', 'distinct'],
            'lines.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.unit_price' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.override_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
