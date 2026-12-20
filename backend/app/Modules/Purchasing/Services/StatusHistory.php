<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Models\PurchasingStatusHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

final class StatusHistory
{
    public function record(DocumentKind $kind, Model $document, string $action, ?string $from, ?string $to, ?string $reason, ?int $actorId): PurchasingStatusHistory
    {
        $entry = new PurchasingStatusHistory([
            'document_type' => $kind->value,
            'document_id' => $document->getKey(),
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
        ]);
        $entry->organization_id = (int) $document->getAttribute('organization_id');
        $entry->actor_id = $actorId;
        $entry->save();

        return $entry;
    }

    /**
     * @return Collection<int, PurchasingStatusHistory>
     */
    public function for(DocumentKind $kind, Model $document): Collection
    {
        return PurchasingStatusHistory::query()
            ->with('actor:id,ulid,name')
            ->where('organization_id', $document->getAttribute('organization_id'))
            ->where('document_type', $kind->value)
            ->where('document_id', $document->getKey())
            ->orderBy('id')
            ->get();
    }
}
