<?php

namespace App\Modules\Imports\Services;

use App\Modules\Shared\Contracts\ReceiptExchangeRates;
use Illuminate\Support\Facades\DB;

/**
 * Implements the Purchasing contract from the rate snapshot stored on the
 * link between the receipt's shipment and the receipt's purchase order. A
 * receipt that is not linked to a shipment has no snapshot (stays refused).
 */
final class ShipmentExchangeRates implements ReceiptExchangeRates
{
    public function rateFor(int $organizationId, int $goodsReceivedNoteId, string $currencyCode): ?string
    {
        $rate = DB::table('import_shipment_grn_links as l')
            ->join('import_shipments as s', 's.id', '=', 'l.import_shipment_id')
            ->join('goods_received_notes as g', 'g.id', '=', 'l.goods_received_note_id')
            ->join('import_shipment_purchase_orders as po', function ($join): void {
                $join->on('po.import_shipment_id', '=', 'l.import_shipment_id')->on('po.purchase_order_id', '=', 'g.purchase_order_id');
            })
            ->where('l.goods_received_note_id', $goodsReceivedNoteId)
            ->where('s.organization_id', $organizationId)
            ->where('po.currency_code', $currencyCode)
            ->whereNotNull('po.exchange_rate')
            ->value('po.exchange_rate');

        return $rate === null ? null : (string) $rate;
    }
}
