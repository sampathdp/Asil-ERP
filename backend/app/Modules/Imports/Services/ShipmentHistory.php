<?php

namespace App\Modules\Imports\Services;

use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Models\ImportShipmentStatusHistory;
use Illuminate\Support\Collection;

final class ShipmentHistory
{
    public function record(ImportShipment $shipment, string $action, ?string $from, ?string $to, ?string $reason, ?int $actorId): ImportShipmentStatusHistory
    {
        $entry = new ImportShipmentStatusHistory([
            'import_shipment_id' => $shipment->id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
        ]);
        $entry->organization_id = $shipment->organization_id;
        $entry->actor_id = $actorId;
        $entry->save();

        return $entry;
    }

    /**
     * @return Collection<int, ImportShipmentStatusHistory>
     */
    public function for(ImportShipment $shipment): Collection
    {
        return ImportShipmentStatusHistory::query()
            ->with('actor:id,ulid,name')
            ->where('organization_id', $shipment->organization_id)
            ->where('import_shipment_id', $shipment->id)
            ->orderBy('id')
            ->get();
    }
}
