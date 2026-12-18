<?php

namespace App\Modules\Products\Http\Requests;

use App\Modules\Products\Models\ProductCategory;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveProductCategoryRequest extends FormRequest
{
    /**
     * Authorise before validating, so a caller without access gets 403/404
     * rather than validation feedback about a record they cannot see.
     */
    public function authorize(): bool
    {
        $record = $this->route('product_category');
        Gate::authorize($record instanceof ProductCategory ? 'update' : 'create', $record instanceof ProductCategory ? $record : ProductCategory::class);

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
        $category = $this->route('product_category');

        return [
            'code' => [
                'required', 'string', 'regex:/^[A-Z0-9\-]{2,20}$/',
                Rule::unique('product_categories', 'code')
                    ->where('organization_id', $user->organizationId())
                    ->ignore($category instanceof ProductCategory ? $category->id : null),
            ],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            /** Public id of the parent category; null for a top-level category. */
            'parent_id' => ['nullable', 'string', 'size:26'],
            'is_active' => ['sometimes', 'boolean'],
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
