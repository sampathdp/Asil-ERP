<?php

namespace App\Modules\Suppliers\Http\Requests;

use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Suppliers\Enums\SupplierDocumentType;
use App\Modules\Suppliers\Enums\SupplierType;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\SupplierPermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Registration (POST) and profile update (PUT).
 *
 * Registration may also carry the proposed commercial terms (`terms`), a bank
 * account (needs suppliers.manage_bank_details) and documents (needs
 * suppliers.manage_documents). Afterwards each of those changes through its
 * own endpoint and permission.
 *
 * Nothing is mandatory beyond name, type and country: a draft can be saved
 * incomplete; the submit action checks what review needs.
 */
class SaveSupplierRequest extends FormRequest
{
    /**
     * Authorise before validating, so a caller without access gets 403/404
     * rather than validation feedback about a record they cannot see.
     */
    public function authorize(): bool
    {
        $record = $this->route('supplier');
        Gate::authorize($record instanceof Supplier ? 'update' : 'create', $record instanceof Supplier ? $record : Supplier::class);

        if (! $record instanceof Supplier) {
            /** @var OrganizationMember $user */
            $user = $this->user();
            if ($this->has('bank_account') && $this->input('bank_account') !== null && ! $user->can(SupplierPermissions::MANAGE_BANK_DETAILS)) {
                throw new AuthorizationException('Adding bank details requires permission to manage supplier bank details.');
            }
            if ($this->filled('documents') && ! $user->can(SupplierPermissions::MANAGE_DOCUMENTS)) {
                throw new AuthorizationException('Attaching documents requires permission to manage supplier documents.');
            }
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalise = [];
        foreach (['business_registration_number', 'tax_registration_number'] as $field) {
            if (is_string($this->input($field))) {
                $normalise[$field] = strtoupper(trim($this->input($field))) ?: null;
            }
        }
        if (is_string($this->input('country_code'))) {
            $normalise['country_code'] = strtoupper(trim($this->input('country_code')));
        }
        if (is_string($this->input('email'))) {
            $normalise['email'] = strtolower(trim($this->input('email'))) ?: null;
        }
        if (is_string($this->input('terms.currency_code'))) {
            $terms = (array) $this->input('terms');
            $terms['currency_code'] = strtoupper(trim((string) $terms['currency_code']));
            $normalise['terms'] = $terms;
        }
        $this->merge($normalise);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var OrganizationMember $user */
        $user = $this->user();
        $supplier = $this->route('supplier');
        $isCreate = ! $supplier instanceof Supplier;

        $rules = [
            'name' => ['required', 'string', 'max:191'],
            /** local, foreign, manufacturer, distributor, import_agent or other. */
            'supplier_type' => ['required', Rule::enum(SupplierType::class)],
            /** Not required, and not in any particular national format (foreign suppliers have their own). */
            'business_registration_number' => [
                'nullable', 'string', 'max:60',
                Rule::unique('suppliers', 'business_registration_number')
                    ->where('organization_id', $user->organizationId())
                    ->where('country_code', strtoupper((string) $this->input('country_code')))
                    ->ignore($isCreate ? null : $supplier->id),
            ],
            'tax_registration_number' => ['nullable', 'string', 'max:60'],
            'contact_person' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email:rfc', 'max:191'],
            'phone' => SupplierRules::phone(),
            'secondary_phone' => SupplierRules::phone(),
            'website' => ['nullable', 'url:http,https', 'max:191'],
            'address_line1' => ['nullable', 'string', 'max:191'],
            'address_line2' => ['nullable', 'string', 'max:191'],
            'city' => ['nullable', 'string', 'max:100'],
            'state_region' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            /** ISO 3166-1 alpha-2, upper case. */
            'country_code' => ['required', 'string', 'regex:/^[A-Z]{2}$/'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'internal_description' => ['nullable', 'string', 'max:5000'],
        ];

        if (! $isCreate) {
            return $rules;
        }

        // Optional blocks: their required fields apply only when the block is sent.
        $rules['terms'] = ['nullable', 'array'];
        $rules['bank_account'] = ['nullable', 'array'];
        $rules['documents'] = ['nullable', 'array', 'max:20'];

        if (is_array($this->input('terms')) && $this->input('terms') !== []) {
            /** Proposed commercial terms, reviewed at approval. */
            $rules += SupplierRules::terms('terms.');
        }
        if (is_array($this->input('bank_account')) && $this->input('bank_account') !== []) {
            $rules += SupplierRules::bank('bank_account.');
        }

        return $rules + [
            'documents.*.file_id' => ['required', 'string', 'size:26'],
            'documents.*.document_type' => ['required', Rule::enum(SupplierDocumentType::class)],
            'documents.*.title' => ['nullable', 'string', 'max:150'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => SupplierRules::PHONE_MESSAGE,
            'secondary_phone.regex' => SupplierRules::PHONE_MESSAGE,
            'business_registration_number.unique' => 'A supplier with this registration number already exists for this country.',
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->checkLocality($validator),
        ];
    }

    private function checkLocality(Validator $validator): void
    {
        $type = SupplierType::tryFrom((string) $this->input('supplier_type'));
        $country = (string) $this->input('country_code');
        if ($type === null || $country === '') {
            return;
        }

        /** @var OrganizationMember $user */
        $user = $this->user();
        $home = (string) Organization::query()->whereKey($user->organizationId())->value('country_code');

        if ($type === SupplierType::Local && $country !== $home) {
            $validator->errors()->add('country_code', "A local supplier must be in {$home}. Choose type \"Foreign supplier\" for suppliers abroad.");
        }
        if ($type === SupplierType::Foreign && $country === $home) {
            $validator->errors()->add('country_code', "A foreign supplier cannot be in {$home}. Choose type \"Local supplier\".");
        }
    }
}
