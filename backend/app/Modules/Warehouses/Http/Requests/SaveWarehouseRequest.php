<?php

namespace App\Modules\Warehouses\Http\Requests;

use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveWarehouseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $warehouse = $this->route('warehouse');
        Gate::authorize($warehouse instanceof Warehouse ? 'update' : 'create', $warehouse instanceof Warehouse ? $warehouse : Warehouse::class);

        return true;
    }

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
        $warehouse = $this->route('warehouse');

        return [
            'code' => [
                'required', 'string', 'regex:/^[A-Z0-9\-]{2,20}$/',
                Rule::unique('warehouses', 'code')
                    ->where('organization_id', $user->organizationId())
                    ->ignore($warehouse instanceof Warehouse ? $warehouse->id : null),
            ],
            'name' => ['required', 'string', 'max:150'],
            /** Public id of the branch the warehouse belongs to. */
            'branch_id' => ['required', 'string', 'size:26'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]+$/'],
            'address_line1' => ['nullable', 'string', 'max:191'],
            'address_line2' => ['nullable', 'string', 'max:191'],
            'city' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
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
