<?php

namespace App\Modules\AccountsReceivable\Models;

use App\Modules\AccountsReceivable\Enums\Direction;
use App\Modules\AccountsReceivable\Enums\EntryType;
use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only customer subledger row.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int|null $branch_id
 * @property int $receivable_account_id
 * @property int $customer_id
 * @property EntryType $entry_type
 * @property Direction $direction
 * @property string $amount
 * @property string $currency_code
 * @property Carbon $entry_date
 * @property Carbon $posting_date
 * @property Carbon|null $due_date
 * @property string|null $number
 * @property string $source_type
 * @property int $source_id
 * @property int|null $sales_representative_id
 * @property int|null $reverses_entry_id
 * @property string|null $description
 * @property string $gl_status
 * @property int|null $posted_by
 */
class ReceivableEntry extends Model
{
    use HasPublicUlid;

    public const UPDATED_AT = null;

    protected $table = 'customer_receivable_entries';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Receivable entries are immutable; post a reversal.'));
        static::deleting(fn () => throw new LogicException('Receivable entries are immutable; post a reversal.'));
    }

    protected function casts(): array
    {
        return ['entry_type' => EntryType::class, 'direction' => Direction::class, 'entry_date' => 'date', 'posting_date' => 'date', 'due_date' => 'date'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
