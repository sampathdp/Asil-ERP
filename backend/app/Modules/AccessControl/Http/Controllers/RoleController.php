<?php

namespace App\Modules\AccessControl\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\AccessControl\Actions\SaveRole;
use App\Modules\AccessControl\Http\Requests\SaveRoleRequest;
use App\Modules\AccessControl\Http\Resources\RoleResource;
use App\Modules\AccessControl\Models\Role;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Authorisation is enforced by route middleware (roles.*).
 */
class RoleController extends Controller
{
    /**
     * List roles with their permissions and number of assigned users.
     */
    public function index(): AnonymousResourceCollection
    {
        $roles = Role::query()
            ->with('permissions:id,name')
            ->addSelect(['users_count' => fn (QueryBuilder $query) => $query
                ->from('model_has_roles')
                ->selectRaw('count(*)')
                ->whereColumn('model_has_roles.role_id', 'roles.id')])
            ->orderByDesc('is_system')
            ->orderBy('display_name')
            ->get();

        return RoleResource::collection($roles);
    }

    /**
     * Create a role.
     */
    public function store(SaveRoleRequest $request, SaveRole $action): RoleResource
    {
        /** @var OrganizationMember $actor */
        $actor = $request->user();

        $role = $action->create(
            $actor,
            (string) $request->validated('display_name'),
            $request->validated('description'),
            $request->permissions() ?? [],
        );

        return RoleResource::make($role->load('permissions'))->withMessage('Role created.');
    }

    /**
     * Show a role.
     */
    public function show(Role $role): RoleResource
    {
        $role->load('permissions:id,name');
        $role->setAttribute('users_count', DB::table('model_has_roles')->where('role_id', $role->id)->count());

        return RoleResource::make($role);
    }

    /**
     * Update a role's name, description and/or permissions.
     */
    public function update(SaveRoleRequest $request, Role $role, SaveRole $action): RoleResource
    {
        /** @var OrganizationMember $actor */
        $actor = $request->user();

        $role = $action->update(
            $actor,
            $role,
            (string) $request->validated('display_name'),
            $request->validated('description'),
            $request->permissions(),
        );

        return RoleResource::make($role->load('permissions'))->withMessage('Role updated.');
    }

    /**
     * Delete a custom role that is not assigned to anyone.
     */
    public function destroy(Request $request, Role $role, SaveRole $action): JsonResponse
    {
        $action->delete($role);

        return ApiResponse::message('Role deleted.');
    }
}
