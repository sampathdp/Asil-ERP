<?php

namespace App\Modules\Suppliers\Http\Requests;

use App\Modules\Shared\Http\Requests\ReasonRequest;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Support\Facades\Gate;

/**
 * A reason-carrying supplier action (reject, deactivate, remove document).
 * Authorises before validating so the reason rules never leak to a caller
 * who may not perform the action.
 */
class SupplierReasonRequest extends ReasonRequest
{
    private const ABILITIES = [
        'suppliers.reject' => 'reject',
        'suppliers.deactivate' => 'changeStatus',
        'suppliers.documents.remove' => 'manageDocuments',
    ];

    public function authorize(): bool
    {
        $record = $this->route('supplier');
        $name = str_replace('api.v1.', '', (string) $this->route()?->getName());
        $ability = self::ABILITIES[$name] ?? null;

        if ($record instanceof Supplier && $ability !== null) {
            Gate::authorize($ability, $record);
        }

        return true;
    }
}
