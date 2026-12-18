<?php

namespace App\Modules\AccessControl\Models;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * @property int $id
 * @property string $ulid
 * @property string $name
 * @property string $display_name
 * @property string|null $description
 * @property bool $is_system
 * @property string $guard_name
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Role extends SpatieRole
{
    use HasPublicUlid;

    /**
     * All roles belong to the session guard. Never read the guard from
     * auth.defaults.guard at runtime: auth:sanctum switches it to "sanctum".
     */
    public const GUARD = 'web';

    protected $fillable = ['name', 'display_name', 'description', 'is_system', 'guard_name'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    public function isSuperAdmin(): bool
    {
        return $this->name === SystemRole::SuperAdmin->value;
    }

    public function assignedUserCount(): int
    {
        return DB::table('model_has_roles')->where('role_id', $this->id)->count();
    }
}
