<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\AccessControl\AccessControlPermissions;
use App\Modules\AccessControl\Models\Role;
use App\Modules\Audit\AuditPermissions;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Identity\IdentityPermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\OrganizationPermissions;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Application-layer composition across modules (the only place allowed to
 * depend on several modules at once). Each figure is included only when the
 * user may see the underlying data.
 */
class DashboardController extends Controller
{
    /**
     * Summary figures for the admin dashboard.
     */
    public function summary(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $organizationId = $user->organization_id;
        $cards = [];

        if ($user->can(IdentityPermissions::USERS_VIEW)) {
            $cards['active_users'] = User::query()
                ->where('organization_id', $organizationId)
                ->where('status', UserStatus::Active)
                ->count();
            $cards['inactive_users'] = User::query()
                ->where('organization_id', $organizationId)
                ->where('status', UserStatus::Inactive)
                ->count();
        }

        if ($user->can(OrganizationPermissions::BRANCHES_VIEW)) {
            $cards['active_branches'] = Branch::query()
                ->where('organization_id', $organizationId)
                ->where('is_active', true)
                ->count();
        }

        if ($user->can(AccessControlPermissions::ROLES_VIEW)) {
            $cards['roles'] = Role::query()->count();
        }

        $recentActivity = null;
        if ($user->can(AuditPermissions::VIEW)) {
            $recentActivity = AuditLog::query()
                ->with('actor:id,ulid,name')
                ->latest('created_at')
                ->latest('id')
                ->limit(8)
                ->get()
                ->map(fn (AuditLog $log) => [
                    'id' => $log->ulid,
                    'event' => $log->event,
                    'module' => $log->module,
                    'actor' => $log->actor?->getAttribute('name'),
                    'created_at' => $log->created_at->toIso8601String(),
                ])
                ->all();
        }

        return ApiResponse::message('Dashboard loaded.', [
            'cards' => $cards,
            'recent_activity' => $recentActivity,
        ]);
    }
}
