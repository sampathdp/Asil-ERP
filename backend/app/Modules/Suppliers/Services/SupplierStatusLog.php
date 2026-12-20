<?php

namespace App\Modules\Suppliers\Services;

use App\Modules\Suppliers\Enums\SupplierStatus;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierStatusHistory;

/**
 * Writes the append-only lifecycle history (who did what, when, why).
 */
final class SupplierStatusLog
{
    public function record(Supplier $supplier, string $action, ?SupplierStatus $from, SupplierStatus $to, ?string $reason, ?int $actorId): SupplierStatusHistory
    {
        $entry = new SupplierStatusHistory([
            'supplier_id' => $supplier->id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'performed_by' => $actorId,
        ]);
        $entry->save();

        return $entry;
    }
}
