<?php

namespace App\Modules\System\Http\Middleware;

use App\Modules\Shared\Http\ApiResponse;
use App\Modules\System\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Makes "create" style requests safe to retry (double clicks, flaky networks).
 *
 * The client sends `Idempotency-Key: <uuid/ulid>` with a POST. The first request
 * claims the key (unique index on user + key, committed immediately); retries
 * with the same key and same payload receive the stored response
 * (`Idempotent-Replayed: true`); the same key with a different payload is
 * rejected; a retry while the first is still running gets 409.
 *
 * Use `idempotent:required` to reject requests without a key.
 */
class EnforceIdempotency
{
    public const HEADER = 'Idempotency-Key';

    public function handle(Request $request, Closure $next, string $mode = 'optional'): Response
    {
        $key = $request->headers->get(self::HEADER);
        $user = $request->user();

        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true) || $user === null) {
            return $next($request);
        }

        if ($key === null || $key === '') {
            return $mode === 'required'
                ? ApiResponse::error('An Idempotency-Key header is required for this request.', 'IDEMPOTENCY_KEY_REQUIRED', 400)
                : $next($request);
        }

        if (preg_match('/^[A-Za-z0-9\-_]{16,100}$/', $key) !== 1) {
            return ApiResponse::error('The Idempotency-Key header is invalid.', 'IDEMPOTENCY_KEY_INVALID', 400);
        }

        $userId = (int) $user->getAuthIdentifier();
        $hash = hash('sha256', $request->method().'|'.$request->path().'|'.$request->getContent());

        try {
            $record = IdempotencyKey::query()->create([
                'user_id' => $userId,
                'idempotency_key' => $key,
                'request_method' => $request->method(),
                'request_path' => mb_substr($request->path(), 0, 255),
                'request_hash' => $hash,
                'status' => IdempotencyKey::STATUS_PROCESSING,
                'expires_at' => now()->addHours((int) config('erp.idempotency.ttl_hours')),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->handleExisting($request, $next, $userId, $key, $hash);
        }

        return $this->process($request, $next, $record);
    }

    private function handleExisting(Request $request, Closure $next, int $userId, string $key, string $hash): Response
    {
        /** @var IdempotencyKey $existing */
        $existing = IdempotencyKey::query()
            ->where('user_id', $userId)
            ->where('idempotency_key', $key)
            ->firstOrFail();

        if (! hash_equals($existing->request_hash, $hash)) {
            return ApiResponse::error('This Idempotency-Key was already used for a different request.', 'IDEMPOTENCY_KEY_REUSED', 422);
        }

        if ($existing->status === IdempotencyKey::STATUS_COMPLETED) {
            return response((string) $existing->response_body, (int) $existing->response_status, [
                'Content-Type' => 'application/json',
                'Idempotent-Replayed' => 'true',
            ]);
        }

        $abandonAfter = (int) config('erp.idempotency.abandon_after_seconds');
        if ($existing->created_at->lt(now()->subSeconds($abandonAfter))) {
            // The original request died without completing (e.g. process crash).
            // Take the key over atomically so only one retry proceeds.
            $claimed = IdempotencyKey::query()
                ->whereKey($existing->id)
                ->where('status', IdempotencyKey::STATUS_PROCESSING)
                ->where('created_at', $existing->created_at)
                ->update(['created_at' => now(), 'updated_at' => now()]);

            if ($claimed === 1) {
                return $this->process($request, $next, $existing->refresh());
            }
        }

        return ApiResponse::error('A request with this Idempotency-Key is still being processed.', 'IDEMPOTENCY_IN_PROGRESS', 409);
    }

    private function process(Request $request, Closure $next, IdempotencyKey $record): Response
    {
        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $record->delete();

            throw $exception;
        }

        // Server errors are not cached: the client may retry with the same key.
        if ($response->getStatusCode() >= 500) {
            $record->delete();

            return $response;
        }

        $record->forceFill([
            'status' => IdempotencyKey::STATUS_COMPLETED,
            'response_status' => $response->getStatusCode(),
            'response_body' => (string) $response->getContent(),
        ])->save();

        return $response;
    }
}
