<?php

namespace App\Modules\Warehouses\Http\Requests;

use App\Modules\Warehouses\Enums\LocationType;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveWarehouseLocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $warehouse = $this->route('warehouse');
        if ($warehouse instanceof Warehouse) {
            Gate::authorize('manageLocations', $warehouse);
        }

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
        $warehouse = $this->route('warehouse');
        $location = $this->route('location');

        return [
            'code' => [
                'required', 'string', 'regex:/^[A-Z0-9\-\.]{1,30}$/',
                Rule::unique('warehouse_locations', 'code')
                    ->where('warehouse_id', $warehouse instanceof Warehouse ? $warehouse->id : 0)
                    ->ignore($location instanceof WarehouseLocation ? $location->id : null),
            ],
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::enum(LocationType::class)],
            /** Public id of the parent location in the same warehouse. */
            'parent_id' => ['nullable', 'string', 'size:26'],
            'is_active' => ['sometimes', 'boolean'],
            /** False for quarantine and damaged-goods locations: stock there is never available to sell. */
            'is_saleable' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['code.regex' => 'Use letters, numbers, dashes and dots only (up to 30 characters).'];
    }
}
