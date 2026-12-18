<?php

namespace App\Modules\Shared\Contracts;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The authenticated actor as seen by modules other than Identity. Lets
 * Organization, System and Files authorise against "the current user's
 * organization" without importing the Identity module's User model (Identity
 * itself depends on Organization, so the reverse import would be a cycle).
 */
interface OrganizationMember extends Authenticatable, Authorizable
{
    public function organizationId(): int;

    public function publicId(): string;

    public function isSuperAdmin(): bool;

    /**
     * The branch the user is bound to, or null when the user works across all
     * branches. Modules that scope by branch (inventory) use this.
     */
    public function branchId(): ?int;
}
