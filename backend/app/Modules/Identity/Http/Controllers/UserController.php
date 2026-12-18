<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\AccessControl\Http\Resources\RoleResource;
use App\Modules\AccessControl\Models\Role;
use App\Modules\Identity\Actions\ManageUsers;
use App\Modules\Identity\Data\UserData;
use App\Modules\Identity\Http\Requests\SaveUserRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Shared\Http\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class UserController extends Controller
{
    /**
     * List users of the current organization.
     *
     * Search: name, email, phone. Filters: filter[status], filter[role] (role name),
     * filter[branch_id] (public id). Sort: name, email, created_at, last_login_at.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', User::class);

        /** @var User $actor */
        $actor = $request->user();

        $users = ListQuery::for(
            User::query()->where('organization_id', $actor->organization_id)->with(['branch', 'roles']),
            $request,
        )
            ->searchable(['name', 'email', 'phone'])
            ->filters([
                'status' => 'status',
                'role' => fn (Builder $query, string $role) => $query->whereHas('roles', fn (Builder $roles) => $roles->where('name', $role)),
                'branch_id' => fn (Builder $query, string $ulid) => $query->whereIn('branch_id', Branch::query()->select('id')->where('ulid', $ulid)),
            ])
            ->sorts([
                'name' => 'name',
                'email' => 'email',
                'created_at' => 'created_at',
                'last_login_at' => 'last_login_at',
            ], ['name'])
            ->paginate();

        return UserResource::collection($users);
    }

    /**
     * Create a user with a temporary password and one or more roles.
     */
    public function store(SaveUserRequest $request, ManageUsers $users): UserResource
    {
        Gate::authorize('create', User::class);

        /** @var User $actor */
        $actor = $request->user();
        $user = $users->create($actor, UserData::fromValidated($request->validated()));

        return UserResource::make($user->load(['branch', 'roles']))->withMessage('User created.');
    }

    /**
     * Show a user.
     */
    public function show(User $user): UserResource
    {
        Gate::authorize('view', $user);

        return UserResource::make($user->load(['branch', 'roles']));
    }

    /**
     * Update a user's details and (with users.assign_roles) roles.
     */
    public function update(SaveUserRequest $request, User $user, ManageUsers $users): UserResource
    {
        Gate::authorize('update', $user);

        /** @var User $actor */
        $actor = $request->user();
        $user = $users->update($actor, $user, UserData::fromValidated($request->validated()));

        return UserResource::make($user->load(['branch', 'roles']))->withMessage('User updated.');
    }

    /**
     * Deactivate a user and end all of their sessions.
     */
    public function deactivate(Request $request, User $user, ManageUsers $users): UserResource
    {
        Gate::authorize('changeStatus', $user);

        /** @var User $actor */
        $actor = $request->user();

        return UserResource::make($users->deactivate($actor, $user)->load(['branch', 'roles']))->withMessage('User deactivated.');
    }

    /**
     * Re-activate a user.
     */
    public function activate(Request $request, User $user, ManageUsers $users): UserResource
    {
        Gate::authorize('changeStatus', $user);

        /** @var User $actor */
        $actor = $request->user();

        return UserResource::make($users->activate($actor, $user)->load(['branch', 'roles']))->withMessage('User activated.');
    }

    /**
     * Options for user forms: assignable roles.
     */
    public function roleOptions(): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', User::class);

        return RoleResource::collection(
            Role::query()->orderByDesc('is_system')->orderBy('display_name')->get()
        );
    }
}
