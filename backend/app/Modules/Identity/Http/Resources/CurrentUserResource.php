<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Http\Request;

/**
 * The signed-in user plus the effective permission list the SPA uses to show
 * or hide UI. The backend still checks every request; this list is a UX hint.
 *
 * @mixin User
 */
class CurrentUserResource extends UserResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $permissions = $this->isSuperAdmin()
            ? app(PermissionRegistry::class)->names()
            : $this->getAllPermissions()->pluck('name')->sort()->values()->all();

        return array_merge(parent::toArray($request), [
            'is_super_admin' => $this->isSuperAdmin(),
            /** @var list<string> */
            'permissions' => $permissions,
            'organization' => [
                'id' => $this->organization->ulid,
                'name' => $this->organization->name,
                'base_currency' => $this->organization->base_currency,
                'timezone' => $this->organization->timezone,
            ],
        ]);
    }
}
