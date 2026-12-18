<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Enums\AuthEventType;
use App\Modules\Identity\Models\AuthenticationEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\RequestContext;

/**
 * Security event log for authentication. Never stores passwords or tokens.
 */
final class AuthEventRecorder
{
    public function __construct(private readonly RequestContext $context) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(AuthEventType $event, ?User $user = null, ?string $email = null, array $metadata = []): void
    {
        AuthenticationEvent::query()->create([
            'user_id' => $user?->id,
            'event' => $event,
            'email' => $email !== null ? mb_substr(mb_strtolower($email), 0, 191) : $user?->email,
            'ip_address' => $this->context->ipAddress(),
            'user_agent' => $this->context->userAgent(),
            'correlation_id' => $this->context->correlationId(),
            'metadata' => $metadata === [] ? null : $metadata,
        ]);
    }
}
