<?php

namespace App\Modules\AccountsReceivable\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int|null $branch_id
 * @property int $customer_id
 * @property int $customer_credit_note_id
 * @property int $sales_invoice_id
 * @property string $currency_code
 * @property string $amount
 * @property string $allocated_amount
 * @property string $status
 * @property string|null $status_reason
 * @property int $ledger_entry_id
 * @property int|null $reversal_entry_id
 * @property Carbon|null $posted_at
 * @property Carbon|null $reversed_at
 */
class CustomerCreditPosting extends Model
{
    use HasPublicUlid;

    public const POSTED = 'posted';

    public const REVERSED = 'reversed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['posted_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    public function unallocated(): string
    {
        return (string) BigDecimal::of($this->amount)->minus($this->allocated_amount)->toScale(4);
    }

    public function ledgerEntry(): ReceivableEntry
    {
        return ReceivableEntry::query()->findOrFail($this->ledger_entry_id);
    }
}
