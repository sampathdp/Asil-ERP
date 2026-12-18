<?php

namespace App\Modules\Products\Http\Requests;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveProductRequest extends FormRequest
{
    /**
     * Authorise before validating, so a caller without access gets 403/404
     * rather than validation feedback about a record they cannot see.
     */
    public function authorize(): bool
    {
        $record = $this->route('product');
        Gate::authorize($record instanceof Product ? 'update' : 'create', $record instanceof Product ? $record : Product::class);

        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['part_number', 'barcode'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field)) === '' ? null : strtoupper(trim($this->input($field)))]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var OrganizationMember $user */
        $user = $this->user();
        $product = $this->route('product');

        return [
            /** As printed on the part; uniqueness ignores spaces and punctuation. */
            'part_number' => ['required', 'string', 'max:60', 'regex:/^[A-Z0-9][A-Z0-9\-\.\/\s]*$/'],
            'description' => ['required', 'string', 'max:255'],
            'details' => ['nullable', 'string', 'max:5000'],
            /** Public id of a product category. */
            'category_id' => ['nullable', 'string', 'size:26'],
            /** Public id of a unit of measure. */
            'unit_of_measure_id' => ['required', 'string', 'size:26'],
            /** Barcode / QR payload printed on the label. */
            'barcode' => [
                'nullable', 'string', 'max:64', 'regex:/^[\x21-\x7E]+$/',
                Rule::unique('products', 'barcode')
                    ->where('organization_id', $user->organizationId())
                    ->ignore($product instanceof Product ? $product->id : null),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'part_number.regex' => 'Use letters, digits, spaces and - . / only.',
            'barcode.regex' => 'The barcode may not contain spaces or special characters.',
            'barcode.unique' => 'Another product already uses this barcode.',
        ];
    }
}
