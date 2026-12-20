<?php

namespace App\Modules\Purchasing\Http\Requests;

use App\Modules\Purchasing\Enums\PaymentMethod;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveSupplierPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $payment = $this->route('supplier_payment');
        if ($payment instanceof SupplierPayment) {
            Gate::authorize('update', $payment);
        } else {
            if (! $this->user()?->can(P::PAYMENTS_CREATE)) {
                throw new AuthorizationException;
            }
            if ($this->filled('allocations') && ! $this->user()->can(P::PAYMENTS_ALLOCATE)) {
                throw new AuthorizationException;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = ! $this->route('supplier_payment') instanceof SupplierPayment;

        return [
            /** Public id of the supplier (create only). */
            'supplier_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            /** Must equal the supplier account currency when given. */
            'currency_code' => ['nullable', 'string', 'size:3'],
            'amount' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            /** Requires purchasing view_bank_details to read back in full. */
            'bank_account_reference' => ['nullable', 'string', 'max:100'],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
            /** Required for cheques. */
            'cheque_number' => ['nullable', 'string', 'max:50'],
            'cheque_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            /** Optional allocations on creation (create only); the rest of the amount is an advance. */
            'allocations' => [$creating ? 'nullable' : 'prohibited', 'array', 'max:50'],
            'allocations.*.invoice_id' => ['required', 'string', 'size:26'],
            'allocations.*.amount' => ['required', 'string', 'regex:'.Amounts::REGEX],
        ];
    }
}
