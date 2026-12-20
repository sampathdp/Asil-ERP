<?php

namespace App\Modules\Imports\Models;

use App\Modules\Purchasing\Models\GoodsReceivedNote;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $import_shipment_id
 * @property int $goods_received_note_id
 * @property int|null $linked_by
 * @property-read GoodsReceivedNote $note
 * @property-read ImportShipment $shipment
 */
class ImportShipmentGrnLink extends Model
{
    protected $table = 'import_shipment_grn_links';

    protected $guarded = ['id'];

    /** @return BelongsTo<GoodsReceivedNote, $this> */
    public function note(): BelongsTo
    {
        return $this->belongsTo(GoodsReceivedNote::class, 'goods_received_note_id');
    }

    /** @return BelongsTo<ImportShipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(ImportShipment::class, 'import_shipment_id');
    }
}
