<?php

namespace App\Modules\Shared\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Per-request metadata (correlation id, client IP, user agent) for logs, audit
 * records and error responses. Bound as a scoped singleton so queue workers get
 * a fresh instance per job.
 */
final class RequestContext
{
    private ?string $correlationId = null;

    public function __construct(private readonly ?Request $request = null) {}

    public function correlationId(): string
    {
        return $this->correlationId ??= (string) Str::ulid();
    }

    public function setCorrelationId(string $correlationId): void
    {
        $this->correlationId = $correlationId;
    }

    public function ipAddress(): ?string
    {
        return $this->request?->ip();
    }

    public function userAgent(): ?string
    {
        $agent = $this->request?->userAgent();

        return $agent === null ? null : Str::limit($agent, 250, '');
    }
}
