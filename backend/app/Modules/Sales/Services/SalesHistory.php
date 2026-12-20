<?php

namespace App\Modules\Sales\Services;

use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Models\SalesStatusHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

final class SalesHistory
{
    public function record(SalesDocumentKind $kind, Model $document, string $action, ?string $from, ?string $to, ?string $reason, ?int $actorId): void
    {
        $entry = new SalesStatusHistory([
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
    }

    /** @return Collection<int, SalesStatusHistory> */
    public function for(SalesDocumentKind $kind, Model $document): Collection
    {
        return SalesStatusHistory::query()->with('actor:id,ulid,name')
            ->where('organization_id', $document->getAttribute('organization_id'))
            ->where('document_type', $kind->value)->where('document_id', $document->getKey())
            ->orderBy('id')->get();
    }
}
