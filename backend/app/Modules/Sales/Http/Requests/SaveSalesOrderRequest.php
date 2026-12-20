<?php

namespace App\Modules\Sales\Http\Requests;

use App\Modules\Sales\Enums\PaymentTerms;
use App\Modules\Sales\Enums\SalesChannel;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveSalesOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('sales_order');
        if ($order instanceof SalesOrder) {
            Gate::authorize('update', $order);
        } elseif (! $this->user()?->can(P::ORDERS_CREATE)) {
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
            /** Public id of an approved, active customer. */
            'customer_id' => ['required', 'string', 'size:26'],
            'warehouse_id' => ['required', 'string', 'size:26'],
            'sales_channel' => ['required', Rule::enum(SalesChannel::class)],
            /** Retail orders must be cash. */
            'payment_terms' => ['required', Rule::enum(PaymentTerms::class)],
            'order_date' => ['required', 'date_format:Y-m-d'],
            'required_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:order_date'],
            'customer_reference' => ['nullable', 'string', 'max:100'],
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'string', 'size:26', 'distinct'],
            'lines.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            /** Only with sales_orders.override_price; the list price is used when omitted. */
            'lines.*.unit_price' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.override_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
