<?php

namespace App\Modules\Products\Http\Requests;

use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveUnitOfMeasureRequest extends FormRequest
{
    /**
     * Authorise before validating, so a caller without access gets 403/404
     * rather than validation feedback about a record they cannot see.
     */
    public function authorize(): bool
    {
        $record = $this->route('unit_of_measure');
        Gate::authorize($record instanceof UnitOfMeasure ? 'update' : 'create', $record instanceof UnitOfMeasure ? $record : UnitOfMeasure::class);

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
        $unit = $this->route('unit_of_measure');

        return [
            'code' => [
                'required', 'string', 'regex:/^[A-Z0-9]{1,10}$/',
                Rule::unique('units_of_measure', 'code')
                    ->where('organization_id', $user->organizationId())
                    ->ignore($unit instanceof UnitOfMeasure ? $unit->id : null),
            ],
            'name' => ['required', 'string', 'max:50'],
            'allows_decimal' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
