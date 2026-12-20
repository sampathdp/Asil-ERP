<?php

namespace App\Modules\Purchasing\Http\Requests;

use App\Modules\Purchasing\Enums\CreditNoteReason;
use App\Modules\Purchasing\Models\SupplierCreditNote;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveSupplierCreditNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        $note = $this->route('supplier_credit_note');
        if ($note instanceof SupplierCreditNote) {
            Gate::authorize('update', $note);
        } elseif (! $this->user()?->can(P::CREDIT_NOTES_CREATE)) {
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
            'supplier_id' => ['required', 'string', 'size:26'],
            /** Posted invoice of the supplier that is being corrected. */
            'supplier_invoice_id' => ['nullable', 'string', 'size:26'],
            /** The supplier's own credit note number (duplicate-protected per supplier). */
            'credit_note_number' => ['required', 'string', 'max:100'],
            'reason_type' => ['required', Rule::enum(CreditNoteReason::class)],
            'credit_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.supplier_invoice_line_id' => ['nullable', 'string', 'size:26'],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.unit_price' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'lines.*.tax_rate' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,4})?$/'],
        ];
    }
}
