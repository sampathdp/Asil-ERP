<?php

namespace App\Modules\Identity\Policies;

use App\Modules\Identity\IdentityPermissions;
use App\Modules\Identity\Models\User;

/**
 * Permission + organization scope. Finer rules (self-deactivation, Super Admin
 * protection, privilege escalation) are business rules enforced in ManageUsers.
 */
class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can(IdentityPermissions::USERS_VIEW);
    }

    public function view(User $actor, User $user): bool
    {
        return $actor->organization_id === $user->organization_id
            && $actor->can(IdentityPermissions::USERS_VIEW);
    }

    public function create(User $actor): bool
    {
        return $actor->can(IdentityPermissions::USERS_CREATE)
            && $actor->can(IdentityPermissions::USERS_ASSIGN_ROLES);
    }

    public function update(User $actor, User $user): bool
    {
        return $actor->organization_id === $user->organization_id
            && $actor->can(IdentityPermissions::USERS_UPDATE);
    }

    public function changeStatus(User $actor, User $user): bool
    {
        return $actor->organization_id === $user->organization_id
            && $actor->can(IdentityPermissions::USERS_DEACTIVATE);
    }
}
