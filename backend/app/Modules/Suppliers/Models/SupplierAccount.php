<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Enums\SupplierAccountStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The payables sub-ledger account of one supplier. It holds no balance: the
 * balance is the sum of its ledger entries. Nobody edits it directly.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $supplier_id
 * @property string $account_reference
 * @property string $currency_code
 * @property SupplierAccountStatus $status
 * @property string|null $internal_notes
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Supplier $supplier
 * @property-read Organization $organization
 */
class SupplierAccount extends Model
{
    use HasPublicUlid;

    protected function casts(): array
    {
        return ['status' => SupplierAccountStatus::class];
    }

    protected $guarded = ['id'];

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<SupplierLedgerEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(SupplierLedgerEntry::class);
    }
}
