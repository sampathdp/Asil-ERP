<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One receipt confirmation at the destination (a transfer may have several).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $stock_transfer_id
 * @property int $sequence
 * @property string $reference_number
 * @property Carbon $transaction_date
 * @property string|null $notes
 * @property int|null $received_by
 * @property Carbon $received_at
 * @property int|null $stock_posting_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read StockTransfer $transfer
 * @property-read Collection<int, StockTransferReceiptLine> $lines
 * @property-read StockPosting|null $posting
 */
class StockTransferReceipt extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $fillable = ['notes'];

    protected function casts(): array
    {
        return ['transaction_date' => 'date', 'received_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<StockTransfer, $this>
     */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    /**
     * @return HasMany<StockTransferReceiptLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(StockTransferReceiptLine::class);
    }

    /**
     * @return BelongsTo<StockPosting, $this>
     */
    public function posting(): BelongsTo
    {
        return $this->belongsTo(StockPosting::class, 'stock_posting_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function receiver(): BelongsTo
    {
        return $this->userRelation('received_by');
    }
}
