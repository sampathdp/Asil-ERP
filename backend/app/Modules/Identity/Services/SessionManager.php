<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Server-side session management on top of the database session driver.
 *
 * Raw session ids are bearer secrets and are never returned by the API; each
 * session is exposed as a SHA-256 based handle instead.
 */
final class SessionManager
{
    /**
     * @return list<array{id: string, ip_address: string|null, user_agent: string|null, last_active_at: string, is_current: bool}>
     */
    public function listFor(User $user, ?string $currentSessionId): array
    {
        return DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn (object $session) => [
                'id' => $this->handle((string) $session->id),
                'ip_address' => $session->ip_address,
                'user_agent' => $session->user_agent === null ? null : mb_substr((string) $session->user_agent, 0, 255),
                'last_active_at' => Carbon::createFromTimestamp((int) $session->last_activity)->toIso8601String(),
                'is_current' => $session->id === $currentSessionId,
            ])
            ->values()
            ->all();
    }

    /**
     * Deletes the user's sessions, optionally keeping one (the current one).
     */
    public function revokeAll(User $user, ?string $exceptSessionId = null): int
    {
        $deleted = DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->delete();

        // Personal access tokens (future mobile clients) are revoked too.
        $user->tokens()->delete();

        return $deleted;
    }

    public function revokeByHandle(User $user, string $handle, ?string $currentSessionId): bool
    {
        $sessionIds = DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->pluck('id');

        foreach ($sessionIds as $sessionId) {
            if ($sessionId !== $currentSessionId && hash_equals($this->handle((string) $sessionId), $handle)) {
                return DB::table(config('session.table', 'sessions'))->where('id', $sessionId)->delete() > 0;
            }
        }

        return false;
    }

    private function handle(string $sessionId): string
    {
        return substr(hash_hmac('sha256', $sessionId, (string) config('app.key')), 0, 32);
    }
}
