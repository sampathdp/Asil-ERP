<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\AttemptLogin;
use App\Modules\Identity\Actions\ManagePasswords;
use App\Modules\Identity\Enums\AuthEventType;
use App\Modules\Identity\Http\Requests\ForgotPasswordRequest;
use App\Modules\Identity\Http\Requests\LoginRequest;
use App\Modules\Identity\Http\Requests\ResetPasswordRequest;
use App\Modules\Identity\Http\Resources\CurrentUserResource;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AuthEventRecorder;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Cookie-based (Sanctum SPA) authentication. The SPA first calls
 * GET /sanctum/csrf-cookie, then sends the XSRF-TOKEN cookie value back in the
 * X-XSRF-TOKEN header on every state-changing request.
 */
class AuthController extends Controller
{
    /**
     * Sign in.
     *
     * @unauthenticated
     */
    public function login(LoginRequest $request, AttemptLogin $action): CurrentUserResource
    {
        $user = $action->handle($request, (string) $request->validated('email'), (string) $request->validated('password'));

        return CurrentUserResource::make($user->load(['organization', 'branch', 'roles']))->withMessage('Signed in.');
    }

    /**
     * Sign out and invalidate the session.
     */
    public function logout(Request $request, AuthEventRecorder $events): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $events->record(AuthEventType::Logout, $user);

        return ApiResponse::message('Signed out.');
    }

    /**
     * The signed-in user with roles and effective permissions.
     */
    public function me(Request $request): CurrentUserResource
    {
        /** @var User $user */
        $user = $request->user();

        return CurrentUserResource::make($user->load(['organization', 'branch', 'roles']));
    }

    /**
     * Request a password reset link. The response is identical whether or not
     * the email belongs to an account.
     *
     * @unauthenticated
     */
    public function forgotPassword(ForgotPasswordRequest $request, ManagePasswords $passwords): JsonResponse
    {
        $passwords->requestReset((string) $request->validated('email'));

        return ApiResponse::message('If an active account exists for that email, a password reset link has been sent.');
    }

    /**
     * Reset the password using the emailed token. Signs out all sessions.
     *
     * @unauthenticated
     */
    public function resetPassword(ResetPasswordRequest $request, ManagePasswords $passwords): JsonResponse
    {
        $passwords->reset(
            (string) $request->validated('email'),
            (string) $request->validated('token'),
            (string) $request->validated('password'),
        );

        return ApiResponse::message('Your password has been reset. You can now sign in.');
    }
}
