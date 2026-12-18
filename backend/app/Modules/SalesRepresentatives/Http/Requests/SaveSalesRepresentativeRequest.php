<?php

namespace App\Modules\SalesRepresentatives\Http\Requests;

use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Validation\IdentityNumbers;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveSalesRepresentativeRequest extends FormRequest
{
    /**
     * Authorise before validating, so a caller without access gets 403/404
     * rather than validation feedback about a record they cannot see.
     */
    public function authorize(): bool
    {
        $record = $this->route('sales_representative');
        Gate::authorize($record instanceof SalesRepresentative ? 'update' : 'create', $record instanceof SalesRepresentative ? $record : SalesRepresentative::class);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['nic_number' => IdentityNumbers::normalizeNic($this->input('nic_number'))]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var OrganizationMember $user */
        $user = $this->user();
        $rep = $this->route('sales_representative');

        return [
            'name' => ['required', 'string', 'max:150'],
            'nic_number' => [
                'required', 'string', 'regex:'.IdentityNumbers::NIC_REGEX,
                Rule::unique('sales_representatives', 'nic_number')
                    ->where('organization_id', $user->organizationId())
                    ->ignore($rep instanceof SalesRepresentative ? $rep->id : null),
            ],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+\-\s()]+$/'],
            'email' => ['nullable', 'email:rfc', 'max:191'],
            'address_line1' => ['required', 'string', 'max:191'],
            'address_line2' => ['nullable', 'string', 'max:191'],
            'city' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:50'],
            /** Public id of the login account to link (optional). */
            'user_id' => ['nullable', 'string', 'size:26'],
            /** Public id of an uploaded file of category identity_document. */
            'nic_document_id' => ['nullable', 'string', 'size:26'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nic_number.regex' => IdentityNumbers::NIC_MESSAGE,
            'nic_number.unique' => 'A sales representative with this NIC number is already registered.',
        ];
    }
}
