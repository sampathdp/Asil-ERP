<?php

namespace App\Modules\Audit\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\AuditLogResource;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Shared\Http\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

class AuditLogController extends Controller
{
    /**
     * List audit records.
     *
     * Filters: filter[module], filter[event], filter[subject_type], filter[subject_id] (public id),
     * filter[actor_id] (public user id), filter[from], filter[to] (YYYY-MM-DD, inclusive).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'filter.from' => ['nullable', 'date_format:Y-m-d'],
            'filter.to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        /** @var class-string<Model> $userModel */
        $userModel = config('auth.providers.users.model');

        $logs = ListQuery::for(AuditLog::query()->with('actor:id,ulid,name'), $request)
            ->searchable(['event', 'correlation_id'])
            ->filters([
                'module' => 'module',
                'event' => 'event',
                'subject_type' => 'auditable_type',
                'subject_id' => 'auditable_ulid',
                'actor_id' => function (Builder $query, string $ulid) use ($userModel): void {
                    $query->whereIn('actor_id', $userModel::query()->select('id')->where('ulid', $ulid));
                },
                'from' => fn (Builder $query, string $date) => $query->where('created_at', '>=', Carbon::parse($date)->startOfDay()),
                'to' => fn (Builder $query, string $date) => $query->where('created_at', '<=', Carbon::parse($date)->endOfDay()),
            ])
            ->sorts(['created_at' => 'created_at'], ['-created_at'])
            ->paginate();

        return AuditLogResource::collection($logs);
    }

    /**
     * Show one audit record.
     */
    public function show(AuditLog $auditLog): AuditLogResource
    {
        return AuditLogResource::make($auditLog->load('actor:id,ulid,name'));
    }
}
