<?php

namespace App\Modules\Identity\Models;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\AccessControl\Models\Role;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int|null $branch_id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string $password
 * @property UserStatus $status
 * @property bool $must_change_password
 * @property Carbon|null $password_changed_at
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property Carbon|null $deactivated_at
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Organization $organization
 * @property-read Branch|null $branch
 */
#[UseFactory(UserFactory::class)]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements OrganizationMember
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPublicUlid, Notifiable;

    use HasRoles {
        roles as protected permissionPackageRoles;
    }

    /**
     * Mass assignment is limited to profile fields. Security-relevant columns
     * (status, organization, password flags) are only set explicitly by actions.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'email', 'phone'];

    protected string $guard_name = 'web';

    protected function casts(): array
    {
        return [
            'status' => UserStatus::class,
            'must_change_password' => 'boolean',
            'password' => 'hashed',
            'password_changed_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * The package relation, typed with this application's Role model
     * (config permission.models.role).
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->permissionPackageRoles();
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    public function organizationId(): int
    {
        return $this->organization_id;
    }

    public function branchId(): ?int
    {
        return $this->branch_id;
    }

    public function publicId(): string
    {
        return $this->ulid;
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(SystemRole::SuperAdmin->value);
    }
}
