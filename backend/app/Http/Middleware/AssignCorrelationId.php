<?php

namespace App\Http\Middleware;

use App\Modules\Shared\Support\RequestContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accepts a well-formed X-Request-Id from the caller (so a frontend action can be
 * traced end to end) or generates one, then attaches it to every log line, audit
 * record and the response.
 */
class AssignCorrelationId
{
    public const HEADER = 'X-Request-Id';

    public function __construct(private readonly RequestContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = $request->headers->get(self::HEADER);

        if (is_string($incoming) && preg_match('/^[A-Za-z0-9\-_]{8,64}$/', $incoming) === 1) {
            $this->context->setCorrelationId($incoming);
        }

        $correlationId = $this->context->correlationId();

        Log::withContext(['correlation_id' => $correlationId]);

        $response = $next($request);
        $response->headers->set(self::HEADER, $correlationId);

        return $response;
    }
}
