<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Shared\Casts\MoneyCast;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Enums\LedgerDirection;
use App\Modules\Suppliers\Enums\LedgerEntryType;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A posted supplier payable entry. Immutable (model guard plus database
 * triggers); a mistake is corrected by a reversal entry. Written only by
 * SupplierLedger::post().
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $supplier_account_id
 * @property LedgerEntryType $entry_type
 * @property LedgerDirection $direction
 * @property Money $amount
 * @property string $currency_code
 * @property Carbon $entry_date
 * @property string $source_type
 * @property int $source_id
 * @property string|null $source_reference
 * @property int|null $reverses_entry_id
 * @property string|null $description
 * @property int|null $posted_by
 * @property Carbon $created_at
 * @property-read SupplierAccount $account
 */
class SupplierLedgerEntry extends Model
{
    use HasPublicUlid;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Supplier ledger entries are immutable; post a reversal.'));
        static::deleting(fn () => throw new LogicException('Supplier ledger entries are immutable; post a reversal.'));
    }

    protected function casts(): array
    {
        return [
            'entry_type' => LedgerEntryType::class,
            'direction' => LedgerDirection::class,
            'amount' => MoneyCast::class.':currency_code',
            'entry_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<SupplierAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(SupplierAccount::class, 'supplier_account_id');
    }
}
