<?php

namespace App\Modules\Suppliers\Http\Requests;

use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SupplierBankAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        $record = $this->route('supplier');
        if ($record instanceof Supplier) {
            Gate::authorize('manageBankDetails', $record);
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('currency_code')) && trim($this->input('currency_code')) !== '') {
            $this->merge(['currency_code' => strtoupper(trim($this->input('currency_code')))]);
        } elseif ($this->has('currency_code')) {
            $this->merge(['currency_code' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isCreate = $this->isMethod('POST');

        return [
            ...SupplierRules::bank(requireNumber: $isCreate),
            /** Make this the default account (the first one always is). Create only. */
            'is_default' => ['sometimes', 'boolean'],
        ];
    }
}
