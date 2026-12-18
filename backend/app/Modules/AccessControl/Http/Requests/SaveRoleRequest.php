<?php

namespace App\Modules\AccessControl\Http\Requests;

use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveRoleRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isCreate = $this->isMethod('post');

        return [
            'display_name' => ['required', 'string', 'min:2', 'max:100', 'regex:/^[\pL\pN\s\-\/&]+$/u'],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => [$isCreate ? 'present' : 'sometimes', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in(app(PermissionRegistry::class)->names())],
        ];
    }

    /**
     * @return list<string>|null
     */
    public function permissions(): ?array
    {
        if (! $this->has('permissions')) {
            return null;
        }

        /** @var list<string> $permissions */
        $permissions = array_values($this->validated('permissions', []));

        return $permissions;
    }
}
