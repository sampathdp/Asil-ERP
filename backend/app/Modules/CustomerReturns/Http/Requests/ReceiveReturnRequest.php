<?php

namespace App\Modules\CustomerReturns\Http\Requests;

use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

class ReceiveReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->user()?->can(P::RECEIVE)) {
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
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.id' => ['required', 'string', 'size:26'],
            /** What physically arrived (zero if nothing did). Never more than requested. */
            'lines.*.quantity_received' => ['required', 'string', 'regex:'.Amounts::REGEX],
        ];
    }
}
