<?php

namespace App\Modules\Audit\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only audit record. Writes go through AuditLogger only.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $actor_id
 * @property string $event
 * @property string $module
 * @property string|null $auditable_type
 * @property int|null $auditable_id
 * @property string|null $auditable_ulid
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property array<string, mixed>|null $metadata
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $correlation_id
 * @property Carbon $created_at
 * @property-read Model|null $actor
 */
class AuditLog extends Model
{
    use HasPublicUlid;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit logs are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit logs are append-only.'));
    }

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Resolved through the auth provider config so the Audit module does not
     * depend on the Identity module (Identity depends on Audit).
     *
     * @return BelongsTo<Model, $this>
     */
    public function actor(): BelongsTo
    {
        /** @var class-string<Model> $userModel */
        $userModel = config('auth.providers.users.model');

        return $this->belongsTo($userModel, 'actor_id');
    }
}
