<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Purchasing\Enums\PurchaseOrderStatus;
use App\Modules\Purchasing\Models\PurchaseOrder;
use Brick\Math\BigDecimal;

/**
 * Derives approved / partially received / fully received from the line
 * quantities. Only accepted quantity fulfils an order. Call inside the
 * transaction that changed the quantities, on a locked order.
 */
final class PurchaseOrderProgress
{
    public function refresh(PurchaseOrder $order): PurchaseOrder
    {
        if (! in_array($order->status, [PurchaseOrderStatus::Approved, PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::FullyReceived], true)) {
            return $order;
        }

        $anyReceived = false;
        $allReceived = true;
        foreach ($order->lines()->get() as $line) {
            $anyReceived = $anyReceived || BigDecimal::of($line->quantity_received)->isPositive();
            $allReceived = $allReceived && $line->outstanding()->isZero();
        }

        $target = match (true) {
            $allReceived && $anyReceived => PurchaseOrderStatus::FullyReceived,
            $anyReceived => PurchaseOrderStatus::PartiallyReceived,
            default => PurchaseOrderStatus::Approved,
        };

        if ($target !== $order->status) {
            $order->status = $target;
            $order->save();
        }

        return $order;
    }
}
