<?php

namespace App\Modules\Suppliers\Http\Requests;

use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SupplierContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        $record = $this->route('supplier');
        if ($record instanceof Supplier) {
            Gate::authorize('manageContacts', $record);
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email'))) ?: null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'designation' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email:rfc', 'max:191'],
            'mobile' => SupplierRules::phone(),
            'office_phone' => SupplierRules::phone(),
            /** Only when different from the mobile number. */
            'whatsapp_number' => SupplierRules::phone(),
            'notes' => ['nullable', 'string', 'max:500'],
            /** Make this the primary contact (the first active contact always is). Create only. */
            'is_primary' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'mobile.regex' => SupplierRules::PHONE_MESSAGE,
            'office_phone.regex' => SupplierRules::PHONE_MESSAGE,
            'whatsapp_number.regex' => SupplierRules::PHONE_MESSAGE,
        ];
    }
}
