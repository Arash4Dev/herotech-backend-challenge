<?php

namespace App\Http\Middleware;

use App\Enums\ErrorCode;
use App\Services\IdempotencyService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware for idempotent reservation requests.
 *
 * - Only applies to POST /api/v1/events/{id}/reservations
 * - Caches terminal responses (201, 409, 422) without request_id
 * - Regenerates request_id on replay
 * - Adds X-Idempotency-Replayed header on replay
 *
 * @see Requirements 3.1-3.7
 */
class IdempotencyMiddleware
{
    /**
     * Minimum length for idempotency key.
     */
    private const MIN_KEY_LENGTH = 1;

    /**
     * Maximum length for idempotency key.
     */
    private const MAX_KEY_LENGTH = 256;

    public function __construct(
        private readonly IdempotencyService $idempotencyService
    ) {}

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Only apply to reservation creation endpoint
        if (! $this->isReservationEndpoint($request)) {
            return $next($request);
        }

        $idempotencyKey = $request->header('Idempotency-Key');

        // No idempotency key - process normally
        if ($idempotencyKey === null || $idempotencyKey === '') {
            return $next($request);
        }

        $requestId = $request->attributes->get('request_id') ?? Str::uuid()->toString();

        // Validate idempotency key format
        if (! $this->isValidIdempotencyKey($idempotencyKey)) {
            return $this->errorResponse(
                ErrorCode::BAD_REQUEST,
                'Invalid Idempotency-Key format. Must be 1-256 characters, alphanumeric with dash/underscore.',
                $requestId
            );
        }

        // Get user and event IDs
        $userId = $this->getUserId($request);
        $eventId = $this->getEventId($request);

        if ($userId === null || $eventId === null) {
            return $next($request);
        }

        // Generate cache key
        $cacheKey = $this->idempotencyService->getKey($userId, $eventId, $idempotencyKey);

        // Check for cached response
        $cached = $this->idempotencyService->getCachedResponse($cacheKey);
        if ($cached !== null) {
            return $this->buildReplayResponse($cached, $requestId);
        }

        // Process request
        /** @var Response $response */
        $response = $next($request);

        // Cache terminal responses
        if ($response instanceof JsonResponse && $this->idempotencyService->shouldCache($response->status())) {
            $this->cacheResponse($cacheKey, $response);
        }

        return $response;
    }

    /**
     * Check if this is the reservation creation endpoint.
     */
    private function isReservationEndpoint(Request $request): bool
    {
        if ($request->method() !== 'POST') {
            return false;
        }

        $path = $request->path();

        // Match: api/v1/events/{id}/reservations
        return (bool) preg_match('#^api/v1/events/\d+/reservations$#', $path);
    }

    /**
     * Validate idempotency key format.
     */
    private function isValidIdempotencyKey(string $key): bool
    {
        $length = strlen($key);

        if ($length < self::MIN_KEY_LENGTH || $length > self::MAX_KEY_LENGTH) {
            return false;
        }

        // Only allow alphanumeric, dash, and underscore
        return (bool) preg_match('/^[A-Za-z0-9_-]+$/', $key);
    }

    /**
     * Get user ID from request.
     */
    private function getUserId(Request $request): ?int
    {
        $user = $request->user();

        return $user?->id;
    }

    /**
     * Get event ID from route parameter.
     */
    private function getEventId(Request $request): ?int
    {
        $eventId = $request->route('eventId') ?? $request->route('event') ?? $request->route('id');

        if ($eventId === null) {
            return null;
        }

        return (int) $eventId;
    }

    /**
     * Build replay response from cached data.
     *
     * @param  array{status_code: int, body: array<string, mixed>, created_at: string}  $cached
     */
    private function buildReplayResponse(array $cached, string $requestId): JsonResponse
    {
        // Rebuild response with NEW request_id (request_id is per-request)
        $body = $cached['body'];
        $body['request_id'] = $requestId;

        return response()
            ->json($body, $cached['status_code'])
            ->header('X-Idempotency-Replayed', 'true')
            ->header('X-Request-ID', $requestId);
    }

    /**
     * Cache response without request_id.
     */
    private function cacheResponse(string $cacheKey, JsonResponse $response): void
    {
        $body = json_decode($response->getContent() ?: '{}', true);

        if (! is_array($body)) {
            return;
        }

        // Remove request_id before caching (it's per-request, not part of idempotent payload)
        unset($body['request_id']);

        $this->idempotencyService->cacheResponse(
            $cacheKey,
            $response->status(),
            $body
        );
    }

    /**
     * Build error response.
     */
    private function errorResponse(ErrorCode $errorCode, string $message, string $requestId): JsonResponse
    {
        return response()
            ->json([
                'success' => false,
                'error' => [
                    'code' => $errorCode->value,
                    'message' => $message,
                ],
                'request_id' => $requestId,
            ], $errorCode->httpStatus())
            ->header('X-Request-ID', $requestId);
    }
}
