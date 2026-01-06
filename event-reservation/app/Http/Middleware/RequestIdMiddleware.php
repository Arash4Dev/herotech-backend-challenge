<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware to generate and manage request IDs for tracing.
 *
 * - X-Request-ID: ALWAYS server-generated UUID (never accept from client)
 * - X-Correlation-ID: Sanitized client-provided ID for distributed tracing
 *
 * @see Requirements 10.5, 10.6, 7.8
 */
class RequestIdMiddleware
{
    /**
     * Maximum length for correlation ID.
     */
    private const MAX_CORRELATION_ID_LENGTH = 128;

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // ALWAYS generate server-side request_id (never accept from client for security)
        $requestId = Str::uuid()->toString();

        // Store client's correlation ID separately if provided (for distributed tracing)
        // Security hardening: validate and truncate correlation ID
        $correlationId = $request->header('X-Correlation-ID');
        if ($correlationId !== null && $correlationId !== '') {
            // Truncate if too long
            $correlationId = substr($correlationId, 0, self::MAX_CORRELATION_ID_LENGTH);

            // Remove control characters and only allow safe characters
            $correlationId = preg_replace('/[^A-Za-z0-9._-]/', '', $correlationId);

            if ($correlationId !== null && $correlationId !== '') {
                $request->attributes->set('correlation_id', $correlationId);
                Log::withContext(['correlation_id' => $correlationId]);
            }
        }

        $request->attributes->set('request_id', $requestId);

        // Add to log context for all related entries
        Log::withContext(['request_id' => $requestId]);

        /** @var Response $response */
        $response = $next($request);

        // Always add X-Request-ID header to response
        $response->headers->set('X-Request-ID', $requestId);

        return $response;
    }
}
