<?php

namespace App\Services;

use App\Enums\ErrorCode;
use Illuminate\Support\Facades\Cache;

/**
 * Service for handling idempotency of reservation requests.
 *
 * Uses Redis to cache terminal responses for 24 hours.
 * Key format: idempotency:{user_id}:reserve:{event_id}:{idempotency_key}
 *
 * @see Requirements 3.1-3.7
 */
class IdempotencyService
{
    /**
     * TTL for cached responses (24 hours in seconds).
     */
    private const CACHE_TTL = 86400;

    /**
     * Generate cache key for idempotency.
     */
    public function getKey(int $userId, int $eventId, string $idempotencyKey): string
    {
        return "idempotency:{$userId}:reserve:{$eventId}:{$idempotencyKey}";
    }

    /**
     * Get cached response if exists.
     *
     * @return array{status_code: int, body: array<string, mixed>, created_at: string}|null
     */
    public function getCachedResponse(string $key): ?array
    {
        /** @var string|null $cached */
        $cached = Cache::get($key);

        if ($cached === null) {
            return null;
        }

        /** @var array<string, mixed>|null $data */
        $data = json_decode($cached, true);

        if (! is_array($data)) {
            return null;
        }

        return $data;
    }

    /**
     * Cache a response.
     *
     * @param  array<string, mixed>  $body  Response body WITHOUT request_id
     */
    public function cacheResponse(string $key, int $statusCode, array $body): void
    {
        $data = [
            'status_code' => $statusCode,
            'body' => $body,
            'created_at' => now()->toIso8601String(),
        ];

        Cache::put($key, json_encode($data), self::CACHE_TTL);
    }

    /**
     * Check if a status code should be cached.
     *
     * Terminal responses (same result on retry) should be cached.
     * Transient errors (may succeed on retry) should NOT be cached.
     */
    public function shouldCache(int $statusCode): bool
    {
        // 201 Created - success
        if ($statusCode === 201) {
            return true;
        }

        // 409 Conflict - terminal errors (EVENT_FULL, RESERVATION_EXISTS, ALREADY_CANCELED)
        if ($statusCode === 409) {
            return true;
        }

        // 422 Validation Error - terminal (input won't change)
        if ($statusCode === 422) {
            return true;
        }

        // 404 Not Found - terminal
        if ($statusCode === 404) {
            return true;
        }

        // 403 Forbidden - terminal
        if ($statusCode === 403) {
            return true;
        }

        // Transient errors - don't cache
        // 500 Internal Error, 429 Rate Limited, 503 Service Unavailable
        return false;
    }

    /**
     * Check if error code is cacheable.
     *
     * Delegates to ErrorCode::isCacheable() as the canonical source of truth.
     */
    public function isErrorCodeCacheable(ErrorCode $errorCode): bool
    {
        return $errorCode->isCacheable();
    }
}
