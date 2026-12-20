<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Purchasing\Enums\MatchStatus;
use App\Modules\Purchasing\Enums\SupplierInvoiceStatus;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use App\Modules\Suppliers\Models\SupplierTerms;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $internal_reference
 * @property int $supplier_id
 * @property int $supplier_terms_id
 * @property int|null $purchase_order_id
 * @property string $invoice_number
 * @property string $invoice_number_normalized
 * @property Carbon $invoice_date
 * @property Carbon $received_date
 * @property Carbon $due_date
 * @property string $currency_code
 * @property string $subtotal
 * @property string $discount_total
 * @property string $tax_total
 * @property string $other_charges
 * @property string $total
 * @property string $amount_settled
 * @property string|null $notes
 * @property SupplierInvoiceStatus $status
 * @property string|null $status_reason
 * @property MatchStatus $match_status
 * @property string|null $exception_reason
 * @property int|null $ledger_entry_id
 * @property int|null $reversal_ledger_entry_id
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property int|null $approved_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property Carbon $created_at
 * @property-read Supplier $supplier
 * @property-read PurchaseOrder|null $order
 */
class SupplierInvoice extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => SupplierInvoiceStatus::class,
            'match_status' => MatchStatus::class,
            'invoice_date' => 'date',
            'received_date' => 'date',
            'due_date' => 'date',
            'matched_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    public static function normalizeNumber(string $number): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $number));
    }

    /** What is still owed on the invoice. */
    public function outstanding(): BigDecimal
    {
        return BigDecimal::of($this->total)->minus($this->amount_settled);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<SupplierTerms, $this> */
    public function supplierTerms(): BelongsTo
    {
        return $this->belongsTo(SupplierTerms::class, 'supplier_terms_id');
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<SupplierLedgerEntry, $this> */
    public function ledgerEntry(): BelongsTo
    {
        return $this->belongsTo(SupplierLedgerEntry::class, 'ledger_entry_id');
    }

    /** @return HasMany<SupplierInvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SupplierInvoiceLine::class)->orderBy('line_no');
    }

    /** @return HasMany<SupplierInvoiceMatch, $this> */
    public function matches(): HasMany
    {
        return $this->hasMany(SupplierInvoiceMatch::class)->orderBy('id');
    }

    /** @return BelongsToMany<GoodsReceivedNote, $this> */
    public function receipts(): BelongsToMany
    {
        return $this->belongsToMany(GoodsReceivedNote::class, 'supplier_invoice_receipts', 'supplier_invoice_id', 'goods_received_note_id');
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

    /** @return BelongsTo<Model, $this> */
    public function poster(): BelongsTo
    {
        return $this->userRelation('posted_by');
    }
}
