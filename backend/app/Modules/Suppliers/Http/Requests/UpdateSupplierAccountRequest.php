<?php

namespace App\Modules\Suppliers\Http\Requests;

use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateSupplierAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        $record = $this->route('supplier');
        if ($record instanceof Supplier) {
            Gate::authorize('manageAccount', $record);
        }

        return true;
    }

    /**
     * Only the internal notes are editable; balances, currency and status are not accepted.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['internal_notes' => ['present', 'nullable', 'string', 'max:5000']];
    }
}
