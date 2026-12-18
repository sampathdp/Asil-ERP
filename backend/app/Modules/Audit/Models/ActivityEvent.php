<?php

namespace App\Modules\Audit\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only record of noteworthy non-mutating access (e.g. sensitive file
 * downloads).
 *
 * @property int $id
 * @property int|null $actor_id
 * @property string $event
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property array<string, mixed>|null $metadata
 */
class ActivityEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Activity events are append-only.'));
        static::deleting(fn () => throw new LogicException('Activity events are append-only.'));
    }

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
