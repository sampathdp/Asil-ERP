<?php

use App\Http\Middleware\AssignCorrelationId;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\SecurityHeaders;
use App\Modules\Identity\Http\Middleware\EnsurePasswordIsChanged;
use App\Modules\Identity\Http\Middleware\EnsureUserIsActive;
use App\Modules\Shared\Exceptions\ApiExceptionRenderer;
use App\Modules\System\Http\Middleware\EnforceIdempotency;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Versioned API: /api/v1/... Future breaking versions get their own file.
            Route::middleware('api')
                ->prefix('api/v1')
                ->name('api.v1.')
                ->group(base_path('routes/api_v1.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA cookie authentication for requests from the first-party frontend.
        $middleware->statefulApi();

        $middleware->prepend(AssignCorrelationId::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->api(prepend: [ForceJsonResponse::class]);

        // Trusted proxies come from config('erp.trusted_proxies'), applied in
        // AppServiceProvider so they also work with a cached configuration.

        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'password.changed' => EnsurePasswordIsChanged::class,
            'idempotent' => EnforceIdempotency::class,
        ]);

        // Every protected API route: authenticated, active, not on a temporary password, rate limited.
        $middleware->group('authenticated', [
            'auth:sanctum',
            'active',
            'password.changed',
            'throttle:api',
        ]);

        // The API never redirects unauthenticated users to a login page.
        $middleware->redirectGuestsTo(fn (Request $request) => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => ApiExceptionRenderer::shouldRender($request));
        $exceptions->render(new ApiExceptionRenderer);

        // Never log credentials that may be in the request when an error is reported.
        $exceptions->dontFlash(['password', 'password_confirmation', 'current_password', 'token']);
    })->create();
