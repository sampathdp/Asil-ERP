<?php

namespace App\Modules\Imports\Services;

use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Purchasing\Enums\GoodsReceiptStatus;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Receiving quantities of a shipment, derived on demand from the POSTED goods
 * receipts linked to it (never stored, so they cannot drift from the ledger).
 * Chain: shipment item -> purchase order line -> receipt line -> stock posting.
 */
final class ShipmentReceiving
{
    /**
     * @return array<int, array{shipped: string, received: string, rejected: string, damaged: string, outstanding: string, excess: string}> by item id
     */
    public function quantities(ImportShipment $shipment): array
    {
        $totals = DB::table('import_shipment_grn_links as l')
            ->join('goods_received_notes as g', 'g.id', '=', 'l.goods_received_note_id')
            ->join('goods_received_note_lines as gl', 'gl.goods_received_note_id', '=', 'g.id')
            ->where('l.import_shipment_id', $shipment->id)
            ->where('g.status', GoodsReceiptStatus::Posted->value)
            ->groupBy('gl.purchase_order_line_id')
            ->selectRaw('gl.purchase_order_line_id, SUM(gl.quantity_accepted) AS accepted, SUM(gl.quantity_rejected) AS rejected, SUM(gl.quantity_damaged) AS damaged')
            ->get()
            ->keyBy('purchase_order_line_id');

        $result = [];
        foreach ($shipment->items as $item) {
            $row = $totals->get($item->purchase_order_line_id);
            $shipped = BigDecimal::of($item->quantity_shipped);
            $received = BigDecimal::of($row->accepted ?? '0');
            $outstanding = $shipped->minus($received);
            $result[$item->id] = [
                'shipped' => (string) $shipped->toScale(4),
                'received' => (string) $received->toScale(4),
                'rejected' => (string) BigDecimal::of($row->rejected ?? '0')->toScale(4),
                'damaged' => (string) BigDecimal::of($row->damaged ?? '0')->toScale(4),
                'outstanding' => (string) ($outstanding->isPositive() ? $outstanding : BigDecimal::zero())->toScale(4),
                'excess' => (string) ($outstanding->isNegative() ? $outstanding->negated() : BigDecimal::zero())->toScale(4),
            ];
        }

        return $result;
    }
}
