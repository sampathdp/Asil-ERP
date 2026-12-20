<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Supplier bank details. The account number and IBAN are encrypted at rest;
 * `masked_account_number` is the only form shown without suppliers.view_bank_details.
 *
 * @property int $id
 * @property string $ulid
 * @property int $supplier_id
 * @property string $account_name
 * @property string $bank_name
 * @property string|null $branch_name
 * @property string $account_number
 * @property string $account_number_last4
 * @property string|null $swift_code
 * @property string|null $iban
 * @property string|null $currency_code
 * @property string|null $notes
 * @property bool $is_default
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Supplier $supplier
 */
class SupplierBankAccount extends Model
{
    use HasPublicUlid;

    protected $fillable = [
        'account_name', 'bank_name', 'branch_name', 'account_number', 'swift_code', 'iban', 'currency_code', 'notes',
    ];

    protected $hidden = ['account_number', 'iban'];

    protected function casts(): array
    {
        return [
            'account_number' => 'encrypted',
            'iban' => 'encrypted',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function maskedAccountNumber(): string
    {
        return '••••'.$this->account_number_last4;
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
