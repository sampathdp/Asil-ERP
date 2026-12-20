<?php

namespace App\Modules\Imports\Models;

use App\Modules\Purchasing\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Link of a purchase order to a shipment, with the exchange-rate snapshot
 * that values the order's items and receipts.
 *
 * @property int $id
 * @property int $import_shipment_id
 * @property int $purchase_order_id
 * @property string $currency_code
 * @property int|null $exchange_rate_id
 * @property string|null $exchange_rate
 * @property-read PurchaseOrder $order
 * @property-read ImportExchangeRate|null $rate
 */
class ImportShipmentOrder extends Model
{
    protected $table = 'import_shipment_purchase_orders';

    protected $guarded = ['id'];

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<ImportExchangeRate, $this> */
    public function rate(): BelongsTo
    {
        return $this->belongsTo(ImportExchangeRate::class, 'exchange_rate_id');
    }

    /** @return BelongsTo<ImportShipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(ImportShipment::class, 'import_shipment_id');
    }
}
