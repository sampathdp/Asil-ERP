<?php

namespace App\Modules\Shared\Exceptions;

use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Converts every exception raised on an API route into the standard error
 * envelope. Internal details (messages of unexpected exceptions, SQL, traces,
 * model class names) are never sent to clients unless APP_DEBUG is on; the
 * correlation_id lets support find the full error in the logs.
 */
final class ApiExceptionRenderer
{
    public static function shouldRender(Request $request): bool
    {
        return $request->is('api/*') || $request->is('sanctum/*') || $request->expectsJson();
    }

    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! self::shouldRender($request)) {
            return null;
        }

        return match (true) {
            $e instanceof ValidationException => ApiResponse::error(
                'The supplied data is invalid.', 'VALIDATION_FAILED', 422, $e->errors()
            ),
            $e instanceof BusinessRuleViolation => ApiResponse::error(
                $e->getMessage(), $e->errorCode, $e->status, $e->errors
            ),
            $e instanceof AuthenticationException => ApiResponse::error(
                'You are not signed in or your session has expired.', 'UNAUTHENTICATED', 401
            ),
            $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => ApiResponse::error(
                'You do not have permission to perform this action.', 'FORBIDDEN', 403
            ),
            // Policies deny records of another organisation with
            // Response::denyAsNotFound(), which arrives here as an HTTP 404.
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException,
            $e instanceof HttpExceptionInterface && $e->getStatusCode() === 404 => ApiResponse::error(
                'The requested resource was not found.', 'NOT_FOUND', 404
            ),
            // A concurrent request created the same record between validation
            // and insert; the unique index is the final guard.
            $e instanceof UniqueConstraintViolationException => ApiResponse::error(
                'A record with the same unique value already exists.', 'DUPLICATE_RECORD', 409
            ),
            $e instanceof MethodNotAllowedHttpException => ApiResponse::error(
                'This HTTP method is not supported for this endpoint.', 'METHOD_NOT_ALLOWED', 405
            ),
            $e instanceof TokenMismatchException => ApiResponse::error(
                'Your session token has expired. Refresh and try again.', 'CSRF_TOKEN_MISMATCH', 419
            ),
            $e instanceof ThrottleRequestsException => $this->withHeaders(ApiResponse::error(
                'Too many requests. Please slow down.', 'TOO_MANY_REQUESTS', 429
            ), $e->getHeaders()),
            $e instanceof HttpExceptionInterface => $this->withHeaders(ApiResponse::error(
                $e->getStatusCode() < 500 && $e->getMessage() !== '' ? $e->getMessage() : 'The request could not be completed.',
                'HTTP_'.$e->getStatusCode(),
                $e->getStatusCode(),
            ), $e->getHeaders()),
            default => $this->serverError($e),
        };
    }

    private function serverError(Throwable $e): JsonResponse
    {
        $extra = config('app.debug')
            ? ['debug' => ['exception' => $e::class, 'message' => $e->getMessage(), 'file' => $e->getFile().':'.$e->getLine()]]
            : [];

        return ApiResponse::error('An unexpected error occurred. Please try again later.', 'SERVER_ERROR', 500, [], $extra);
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    private function withHeaders(JsonResponse $response, array $headers): JsonResponse
    {
        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
