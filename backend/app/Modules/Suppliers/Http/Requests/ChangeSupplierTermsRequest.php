<?php

namespace App\Modules\Suppliers\Http\Requests;

use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * A new version of the supplier's commercial terms. Changing the terms of an
 * approved supplier needs a reason (checked in the action, which knows the status).
 */
class ChangeSupplierTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $record = $this->route('supplier');
        if ($record instanceof Supplier) {
            Gate::authorize('manageTerms', $record);
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('currency_code'))) {
            $this->merge(['currency_code' => strtoupper(trim($this->input('currency_code')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...SupplierRules::terms(),
            /** Why the terms change (required once the supplier is approved). */
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
        ];
    }
}
