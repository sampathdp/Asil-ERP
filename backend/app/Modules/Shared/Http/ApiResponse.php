<?php

namespace App\Modules\Shared\Http;

use App\Modules\Shared\Support\RequestContext;
use Illuminate\Http\JsonResponse;

/**
 * Builders for responses that do not carry an API Resource (plain
 * acknowledgements and all errors). Resource responses use ApiResource, which
 * produces the same envelope.
 *
 * Success: { success: true,  message, data, meta? }
 * Error:   { success: false, message, code, errors?, correlation_id }
 */
final class ApiResponse
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    public static function message(string $message, ?array $data = null, int $status = 200): JsonResponse
    {
        return new JsonResponse([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }

    /**
     * @param  array<string, mixed>  $errors
     * @param  array<string, mixed>  $extra
     */
    public static function error(
        string $message,
        string $code,
        int $status,
        array $errors = [],
        array $extra = [],
    ): JsonResponse {
        $body = [
            'success' => false,
            'message' => $message,
            'code' => $code,
        ];

        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        $body['correlation_id'] = app(RequestContext::class)->correlationId();

        return new JsonResponse(array_merge($body, $extra), $status);
    }
}
