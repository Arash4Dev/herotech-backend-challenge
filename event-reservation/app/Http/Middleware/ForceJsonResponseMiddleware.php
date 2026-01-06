<?php

namespace App\Http\Middleware;

use App\Enums\ErrorCode;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware to enforce JSON request/response for API routes.
 *
 * - If Accept header doesn't include application/json → 406 NOT_ACCEPTABLE
 * - If body exists and Content-Type is not application/json → 415 UNSUPPORTED_MEDIA_TYPE
 *
 * @see Requirements 7.3, 7.4
 */
class ForceJsonResponseMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $request->attributes->get('request_id') ?? Str::uuid()->toString();

        // Check Accept header - must accept application/json
        $acceptHeader = $request->header('Accept', '');
        if (! $this->acceptsJson($acceptHeader)) {
            return $this->errorResponse(
                ErrorCode::BAD_REQUEST,
                'Accept header must include application/json',
                406,
                $requestId
            );
        }

        // Check Content-Type for requests with body
        if ($this->hasBody($request) && ! $this->isJsonContentType($request)) {
            return $this->errorResponse(
                ErrorCode::BAD_REQUEST,
                'Content-Type must be application/json for requests with body',
                415,
                $requestId
            );
        }

        // Force JSON response expectation
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }

    /**
     * Check if Accept header includes application/json.
     */
    private function acceptsJson(string $acceptHeader): bool
    {
        if ($acceptHeader === '' || $acceptHeader === '*/*') {
            return true;
        }

        return str_contains($acceptHeader, 'application/json')
            || str_contains($acceptHeader, '*/*');
    }

    /**
     * Check if request has a body.
     */
    private function hasBody(Request $request): bool
    {
        // Check if there's actual content
        $content = $request->getContent();
        if ($content !== '' && $content !== false) {
            return true;
        }

        // Also check Content-Length header
        $contentLength = $request->header('Content-Length');
        if ($contentLength !== null && (int) $contentLength > 0) {
            return true;
        }

        return false;
    }

    /**
     * Check if Content-Type is application/json.
     */
    private function isJsonContentType(Request $request): bool
    {
        $contentType = $request->header('Content-Type', '');

        return str_contains($contentType, 'application/json');
    }

    /**
     * Build error response.
     */
    private function errorResponse(
        ErrorCode $errorCode,
        string $message,
        int $httpStatus,
        string $requestId
    ): JsonResponse {
        return response()
            ->json([
                'success' => false,
                'error' => [
                    'code' => $errorCode->value,
                    'message' => $message,
                ],
                'request_id' => $requestId,
            ], $httpStatus)
            ->header('X-Request-ID', $requestId);
    }
}
