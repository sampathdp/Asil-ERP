<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\ManagePasswords;
use App\Modules\Identity\Enums\AuthEventType;
use App\Modules\Identity\Http\Requests\ChangePasswordRequest;
use App\Modules\Identity\Http\Requests\UpdateProfileRequest;
use App\Modules\Identity\Http\Resources\CurrentUserResource;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AuthEventRecorder;
use App\Modules\Identity\Services\SessionManager;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Self-service: own profile, password and active sessions.
 */
class ProfileController extends Controller
{
    /**
     * Update own name / phone.
     */
    public function update(UpdateProfileRequest $request): CurrentUserResource
    {
        /** @var User $user */
        $user = $request->user();
        $user->fill($request->validated())->save();

        return CurrentUserResource::make($user->load(['organization', 'branch', 'roles']))->withMessage('Profile updated.');
    }

    /**
     * Change own password. Other sessions are signed out.
     */
    public function changePassword(ChangePasswordRequest $request, ManagePasswords $passwords): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $passwords->change($user, (string) $request->validated('password'), $request->session()->getId());

        return ApiResponse::message('Password changed. Other sessions have been signed out.');
    }

    /**
     * List own active sessions.
     */
    public function sessions(Request $request, SessionManager $sessions): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::message('Sessions loaded.', [
            'sessions' => $sessions->listFor($user, $request->session()->getId()),
        ]);
    }

    /**
     * Sign out every other session.
     */
    public function revokeOtherSessions(Request $request, SessionManager $sessions, AuthEventRecorder $events): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $count = $sessions->revokeAll($user, $request->session()->getId());
        $events->record(AuthEventType::SessionsRevoked, $user, metadata: ['count' => $count]);

        return ApiResponse::message('Other sessions signed out.', ['revoked' => $count]);
    }

    /**
     * Sign out one other session.
     */
    public function revokeSession(Request $request, string $session, SessionManager $sessions, AuthEventRecorder $events): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $sessions->revokeByHandle($user, $session, $request->session()->getId())) {
            return ApiResponse::error('Session not found.', 'NOT_FOUND', 404);
        }

        $events->record(AuthEventType::SessionsRevoked, $user, metadata: ['count' => 1]);

        return ApiResponse::message('Session signed out.');
    }
}
