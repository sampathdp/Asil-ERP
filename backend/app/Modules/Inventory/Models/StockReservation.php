<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Quantity earmarked at one warehouse for one document line. Written only by
 * ReservationService. Does not touch stock balances.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $warehouse_id
 * @property int $product_id
 * @property string $source_type
 * @property int $source_id
 * @property int $source_line_id
 * @property string $quantity
 * @property string $quantity_released
 * @property string $quantity_consumed
 * @property string $status
 * @property int|null $reserved_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class StockReservation extends Model
{
    use HasPublicUlid;

    public const ACTIVE = 'active';

    public const CLOSED = 'closed';

    protected $guarded = ['id'];

    public function outstanding(): BigDecimal
    {
        return BigDecimal::of($this->quantity)->minus($this->quantity_released)->minus($this->quantity_consumed);
    }
}
