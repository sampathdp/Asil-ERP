<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $stock_transfer_id
 * @property int $product_id
 * @property int|null $source_location_id
 * @property int|null $destination_location_id
 * @property string $quantity
 * @property string $dispatched_quantity
 * @property string $received_quantity
 * @property string $lost_quantity
 * @property string|null $dispatch_unit_cost
 * @property string $currency_code
 * @property string|null $notes
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read StockTransfer $transfer
 * @property-read Product $product
 * @property-read WarehouseLocation|null $sourceLocation
 * @property-read WarehouseLocation|null $destinationLocation
 */
class StockTransferLine extends Model
{
    use HasPublicUlid;

    protected $fillable = ['notes'];

    /**
     * Mirrors the column defaults so a line just created holds them too.
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'dispatched_quantity' => '0.0000',
        'received_quantity' => '0.0000',
        'lost_quantity' => '0.0000',
    ];

    /**
     * Dispatched but neither received nor written off yet.
     */
    public function outstandingQuantity(): BigDecimal
    {
        return BigDecimal::of($this->dispatched_quantity)
            ->minus($this->received_quantity)
            ->minus($this->lost_quantity);
    }

    /**
     * @return BelongsTo<StockTransfer, $this>
     */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<WarehouseLocation, $this>
     */
    public function sourceLocation(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'source_location_id');
    }

    /**
     * @return BelongsTo<WarehouseLocation, $this>
     */
    public function destinationLocation(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'destination_location_id');
    }
}
