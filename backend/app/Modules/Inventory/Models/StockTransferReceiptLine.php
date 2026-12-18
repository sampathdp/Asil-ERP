<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $stock_transfer_receipt_id
 * @property int $stock_transfer_line_id
 * @property string $quantity
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read StockTransferLine $line
 */
class StockTransferReceiptLine extends Model
{
    protected $guarded = [];

    /**
     * @return BelongsTo<StockTransferLine, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(StockTransferLine::class, 'stock_transfer_line_id');
    }
}
