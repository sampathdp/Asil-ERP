<?php

namespace App\Modules\CustomerReturns\Http\Requests;

use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

class SaveReasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->user()?->can(P::REASONS_MANAGE)) {
            throw new AuthorizationException;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^[A-Z0-9_]{2,30}$/'],
            'name' => ['required', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
