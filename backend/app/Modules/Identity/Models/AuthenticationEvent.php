<?php

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Enums\AuthEventType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $user_id
 * @property AuthEventType $event
 * @property string|null $email
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $correlation_id
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 */
class AuthenticationEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'event' => AuthEventType::class,
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
