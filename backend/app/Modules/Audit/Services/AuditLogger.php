<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Models\ActivityEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Shared\Support\RequestContext;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes audit and activity records.
 *
 * Call it from inside the same DB transaction as the change it describes, so
 * the change and its audit record commit (or roll back) together. Audit is an
 * explicit call in each action - not a model observer - so every record carries
 * the business meaning of the change ("user.deactivated"), not just a diff.
 */
final class AuditLogger
{
    /**
     * Attribute names never written to audit/activity records.
     */
    private const REDACTED_KEYS = [
        'password', 'password_confirmation', 'current_password', 'remember_token',
        'token', 'api_token', 'secret', 'two_factor_secret', 'two_factor_recovery_codes',
    ];

    public function __construct(
        private readonly RequestContext $context,
        private readonly AuthFactory $auth,
    ) {}

    /**
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        string $event,
        string $module,
        ?Model $subject = null,
        array $oldValues = [],
        array $newValues = [],
        array $metadata = [],
        ?int $actorId = null,
    ): AuditLog {
        return AuditLog::query()->create([
            'actor_id' => $actorId ?? $this->currentUserId(),
            'event' => $event,
            'module' => $module,
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject?->getKey(),
            'auditable_ulid' => $subject?->getAttribute('ulid'),
            'old_values' => $this->clean($oldValues),
            'new_values' => $this->clean($newValues),
            'metadata' => $this->clean($metadata),
            'ip_address' => $this->context->ipAddress(),
            'user_agent' => $this->context->userAgent(),
            'correlation_id' => $this->context->correlationId(),
        ]);
    }

    /**
     * Audit an Eloquent update using the attributes changed by the last save().
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordUpdate(string $event, string $module, Model $subject, array $metadata = []): ?AuditLog
    {
        $changes = $subject->getChanges();
        unset($changes['updated_at']);

        if ($changes === []) {
            return null;
        }

        $previous = array_intersect_key($subject->getPrevious(), $changes);

        return $this->record($event, $module, $subject, $previous, $changes, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function activity(string $event, ?Model $subject = null, array $metadata = []): ActivityEvent
    {
        return ActivityEvent::query()->create([
            'actor_id' => $this->currentUserId(),
            'event' => $event,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'metadata' => $this->clean($metadata),
            'ip_address' => $this->context->ipAddress(),
            'user_agent' => $this->context->userAgent(),
            'correlation_id' => $this->context->correlationId(),
        ]);
    }

    private function currentUserId(): ?int
    {
        $id = $this->auth->guard()->id();

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|null
     */
    private function clean(array $values): ?array
    {
        if ($values === []) {
            return null;
        }

        foreach ($values as $key => $value) {
            if (in_array(strtolower((string) $key), self::REDACTED_KEYS, true)) {
                $values[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $values[$key] = $this->clean($value) ?? [];
            }
        }

        return $values;
    }
}
