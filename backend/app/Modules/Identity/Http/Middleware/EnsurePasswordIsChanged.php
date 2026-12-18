<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Users holding a temporary password (set by an administrator) may only reach
 * the endpoints needed to replace it. Routes that must stay reachable are
 * named in ALLOWED_ROUTES.
 */
class EnsurePasswordIsChanged
{
    private const ALLOWED_ROUTES = [
        'api.v1.auth.me',
        'api.v1.auth.logout',
        'api.v1.profile.password',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->must_change_password
            && ! in_array($request->route()?->getName(), self::ALLOWED_ROUTES, true)) {
            return ApiResponse::error('You must change your temporary password before continuing.', 'PASSWORD_CHANGE_REQUIRED', 403);
        }

        return $next($request);
    }
}
