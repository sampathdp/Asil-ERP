<?php

namespace App\Modules\Customers\Http\Requests;

use App\Modules\Customers\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ReassignCustomerRequest extends FormRequest
{
    /**
     * Authorise before validating, so a caller without access gets 403/404
     * rather than validation feedback about a record they cannot see.
     */
    public function authorize(): bool
    {
        $record = $this->route('customer');
        if ($record instanceof Customer) {
            Gate::authorize('reassign', $record);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Public id of an active representative; null removes the assignment. */
            'sales_representative_id' => ['present', 'nullable', 'string', 'size:26'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
