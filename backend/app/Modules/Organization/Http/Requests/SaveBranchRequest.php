<?php

namespace App\Modules\Organization\Http\Requests;

use App\Modules\Organization\Enums\BranchType;
use App\Modules\Organization\Models\Branch;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveBranchRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var OrganizationMember $user */
        $user = $this->user();
        $branch = $this->route('branch');

        return [
            'code' => [
                'required', 'string', 'regex:/^[A-Z0-9\-]{2,20}$/',
                Rule::unique('branches', 'code')
                    ->where('organization_id', $user->organizationId())
                    ->ignore($branch instanceof Branch ? $branch->id : null),
            ],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::enum(BranchType::class)],
            'is_active' => ['sometimes', 'boolean'],
            'email' => ['nullable', 'email:rfc', 'max:191'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]+$/'],
            'address_line1' => ['nullable', 'string', 'max:191'],
            'address_line2' => ['nullable', 'string', 'max:191'],
            'city' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['code.regex' => 'The code may contain only letters, numbers and dashes (2-20 characters).'];
    }
}
