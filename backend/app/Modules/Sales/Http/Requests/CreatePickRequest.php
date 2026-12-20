<?php

namespace App\Modules\Sales\Http\Requests;

use App\Modules\Sales\SalesPermissions as P;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

class CreatePickRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->user()?->can(P::PICKING_CREATE)) {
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
            'sales_order_id' => ['required', 'string', 'size:26'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
