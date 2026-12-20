<?php

namespace App\Modules\CustomerReturns\Http\Requests;

use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use App\Modules\CustomerReturns\Enums\Disposition;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InspectReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->user()?->can(P::INSPECT)) {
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
            /** Goods not accepted. Rejected plus disposed must equal the quantity received. */
            'lines.*.quantity_rejected' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.inspection_notes' => ['nullable', 'string', 'max:500'],
            'lines.*.warranty_claim' => ['sometimes', 'boolean'],
            /** A reference to a supplier-side return or claim. Nothing is created from it. */
            'lines.*.supplier_return_reference' => ['nullable', 'string', 'max:100'],
            'lines.*.dispositions' => ['present', 'array', 'max:10'],
            'lines.*.dispositions.*.disposition' => ['required', Rule::enum(Disposition::class)],
            'lines.*.dispositions.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            /** Public id of a warehouse location. Quarantine, damaged and scrap need a location that is not saleable. */
            'lines.*.dispositions.*.location_id' => ['nullable', 'string', 'size:26'],
        ];
    }
}
