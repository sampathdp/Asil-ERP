<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Create (POST) and update (PUT) a user. On create a temporary password is
 * required; the user must change it at first login.
 */
class SaveUserRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->route('user');
        $isCreate = ! $user instanceof User;

        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'email' => [
                'required', 'string', 'email:rfc', 'max:191',
                Rule::unique('users', 'email')->ignore($isCreate ? null : $user->id),
            ],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]+$/'],
            'branch_id' => ['nullable', 'string', 'ulid'],
            'role_ids' => [$isCreate ? 'required' : 'sometimes', 'array', 'min:1'],
            'role_ids.*' => ['string', 'ulid', 'distinct'],
            'password' => $isCreate
                ? ['required', 'string', 'confirmed', Password::defaults()]
                : ['prohibited'],
        ];
    }
}
