<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Shared\Http\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Change history of one business record, for record detail screens. Callers
 * authorise access to the record itself; this does not require audit.view
 * (which covers the organisation-wide audit log).
 */
final class AuditTrail
{
    /**
     * @return LengthAwarePaginator<int, AuditLog>
     */
    public function for(Model $subject, Request $request): LengthAwarePaginator
    {
        $query = AuditLog::query()
            ->with('actor:id,ulid,name')
            ->where('auditable_type', $subject->getMorphClass())
            ->where('auditable_id', $subject->getKey());

        return ListQuery::for($query, $request)
            ->filters(['event' => 'event'])
            ->sorts(['created_at' => 'created_at'], ['-created_at'])
            ->paginate();
    }
}
