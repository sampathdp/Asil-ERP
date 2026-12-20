<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Purchasing\Enums\CreditNoteReason;
use App\Modules\Purchasing\Enums\CreditNoteStatus;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $number
 * @property int $supplier_id
 * @property int|null $supplier_invoice_id
 * @property string $credit_note_number
 * @property string $credit_note_number_normalized
 * @property CreditNoteReason $reason_type
 * @property Carbon $credit_date
 * @property string $currency_code
 * @property string $subtotal
 * @property string $tax_total
 * @property string $total
 * @property string $applied_amount
 * @property string|null $notes
 * @property CreditNoteStatus $status
 * @property string|null $status_reason
 * @property int|null $ledger_entry_id
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property int|null $approved_by
 * @property int|null $posted_by
 * @property Carbon $created_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $posted_at
 * @property Carbon|null $reversed_at
 * @property-read Supplier $supplier
 * @property-read SupplierInvoice|null $invoice
 */
class SupplierCreditNote extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => CreditNoteStatus::class,
            'reason_type' => CreditNoteReason::class,
            'credit_date' => 'date',
            'approved_at' => 'datetime',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<SupplierInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    /** @return HasMany<SupplierCreditNoteLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SupplierCreditNoteLine::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Model, $this> */
    public function creator(): BelongsTo
    {
        return $this->userRelation('created_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function approver(): BelongsTo
    {
        return $this->userRelation('approved_by');
    }
}
