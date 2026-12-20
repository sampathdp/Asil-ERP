<?php

namespace App\Modules\CustomerReturns\Http\Requests;

use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

class CreateCreditNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->user()?->can(P::CREDIT_NOTES_CREATE)) {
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
            'customer_return_id' => ['required', 'string', 'size:26'],
            'credit_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            /** Public id of a line of the completed return. */
            'lines.*.return_line_id' => ['required', 'string', 'size:26'],
            /** At most the accepted quantity not already credited. */
            'lines.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
        ];
    }
}
