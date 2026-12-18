<?php

namespace App\Modules\Customers\Http\Requests;

use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Shared\Validation\IdentityNumbers;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Registration (POST) and profile update (PUT). The representative and the
 * credit terms are accepted only at registration; afterwards they change
 * through the reassign and credit-terms endpoints, which require their own
 * permission and a reason.
 */
class SaveCustomerRequest extends FormRequest
{
    private const COORDINATE = '/^-?\d{1,3}(\.\d{1,7})?$/';

    /**
     * Authorise before validating, so a caller without access gets 403/404
     * rather than validation feedback about a record they cannot see.
     */
    public function authorize(): bool
    {
        $record = $this->route('customer');
        Gate::authorize($record instanceof Customer ? 'update' : 'create', $record instanceof Customer ? $record : Customer::class);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['owner_nic_number' => IdentityNumbers::normalizeNic($this->input('owner_nic_number'))]);

        if (is_string($this->input('br_number'))) {
            $this->merge(['br_number' => strtoupper(trim($this->input('br_number'))) ?: null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var OrganizationMember $user */
        $user = $this->user();
        $customer = $this->route('customer');
        $isCreate = ! $customer instanceof Customer;
        $phone = ['string', 'max:30', 'regex:/^[0-9+\-\s()]+$/'];

        $rules = [
            'shop_name' => ['required', 'string', 'max:150'],
            'owner_name' => ['required', 'string', 'max:150'],
            'br_number' => [
                'nullable', 'string', 'max:50',
                Rule::unique('customers', 'br_number')
                    ->where('organization_id', $user->organizationId())
                    ->ignore($isCreate ? null : $customer->id),
            ],
            'owner_nic_number' => ['nullable', 'string', 'regex:'.IdentityNumbers::NIC_REGEX],
            'address_line1' => ['required', 'string', 'max:191'],
            'address_line2' => ['nullable', 'string', 'max:191'],
            'city' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:50'],
            /** Decimal degrees (WGS 84), given together with longitude. */
            'latitude' => ['nullable', 'required_with:longitude', 'regex:'.self::COORDINATE, 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'regex:'.self::COORDINATE, 'numeric', 'between:-180,180'],
            'phone' => ['required', ...$phone],
            'email' => ['nullable', 'email:rfc', 'max:191'],
            'whatsapp_number' => ['nullable', ...$phone],
            /** Public id of an uploaded file of category business_registration. */
            'br_document_id' => ['nullable', 'string', 'size:26'],
            /** Public id of an uploaded file of category identity_document. */
            'owner_nic_document_id' => ['nullable', 'string', 'size:26'],
        ];

        if ($isCreate) {
            return $rules + [
                /** Public id of an active sales representative (optional). */
                'sales_representative_id' => ['nullable', 'string', 'size:26'],
                /** Proposed credit limit, decimal string; 0 = no credit. */
                'credit_limit' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
                /** Days; defaults to the organisation setting finance.default_credit_days. */
                'credit_period_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            ];
        }

        return $rules + [
            'sales_representative_id' => ['prohibited'],
            'credit_limit' => ['prohibited'],
            'credit_period_days' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'owner_nic_number.regex' => IdentityNumbers::NIC_MESSAGE,
            'br_number.unique' => 'A customer with this BR number is already registered.',
            'credit_limit.regex' => Amounts::MESSAGE,
            'latitude.regex' => 'Use decimal degrees with at most 7 decimal places.',
            'longitude.regex' => 'Use decimal degrees with at most 7 decimal places.',
            'sales_representative_id.prohibited' => 'Use the reassign action to change the sales representative.',
            'credit_limit.prohibited' => 'Use the credit terms action to change the credit limit.',
            'credit_period_days.prohibited' => 'Use the credit terms action to change the credit period.',
        ];
    }
}
