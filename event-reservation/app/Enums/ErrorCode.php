<?php

namespace App\Enums;

/**
 * API Error codes enum.
 *
 * Canonical list per Requirement 7.5.
 * Each code maps to a specific HTTP status code.
 */
enum ErrorCode: string
{
    // 404 Not Found
    case EVENT_NOT_FOUND = 'EVENT_NOT_FOUND';
    case RESERVATION_NOT_FOUND = 'RESERVATION_NOT_FOUND';

    // 409 Conflict
    case EVENT_FULL = 'EVENT_FULL';
    case EVENT_NOT_AVAILABLE = 'EVENT_NOT_AVAILABLE';
    case RESERVATION_EXISTS = 'RESERVATION_EXISTS';
    case ALREADY_CANCELED = 'ALREADY_CANCELED';

    // 403 Forbidden
    case FORBIDDEN = 'FORBIDDEN';

    // 422 Validation Error
    case VALIDATION_ERROR = 'VALIDATION_ERROR';

    // 401 Unauthorized
    case UNAUTHORIZED = 'UNAUTHORIZED';

    // 429 Rate Limited
    case RATE_LIMITED = 'RATE_LIMITED';

    // 503 Service Unavailable
    case SERVICE_UNHEALTHY = 'SERVICE_UNHEALTHY';

    // 500 Internal Error
    case INTERNAL_ERROR = 'INTERNAL_ERROR';

    // 400 Bad Request
    case BAD_REQUEST = 'BAD_REQUEST';

    /**
     * Get the HTTP status code for this error.
     */
    public function httpStatus(): int
    {
        return match ($this) {
            self::EVENT_NOT_FOUND, self::RESERVATION_NOT_FOUND => 404,
            self::EVENT_FULL, self::EVENT_NOT_AVAILABLE, self::RESERVATION_EXISTS, self::ALREADY_CANCELED => 409,
            self::FORBIDDEN => 403,
            self::VALIDATION_ERROR => 422,
            self::UNAUTHORIZED => 401,
            self::RATE_LIMITED => 429,
            self::SERVICE_UNHEALTHY => 503,
            self::INTERNAL_ERROR => 500,
            self::BAD_REQUEST => 400,
        };
    }

    /**
     * Get default human-readable message.
     */
    public function defaultMessage(): string
    {
        return match ($this) {
            self::EVENT_NOT_FOUND => 'Event not found',
            self::RESERVATION_NOT_FOUND => 'Reservation not found',
            self::EVENT_FULL => 'Event is at full capacity',
            self::EVENT_NOT_AVAILABLE => 'Event is not available for reservations',
            self::RESERVATION_EXISTS => 'You already have a reservation for this event',
            self::ALREADY_CANCELED => 'Reservation is already canceled',
            self::FORBIDDEN => 'You do not have permission to perform this action',
            self::VALIDATION_ERROR => 'Validation failed',
            self::UNAUTHORIZED => 'Authentication required',
            self::RATE_LIMITED => 'Too many requests, please try again later',
            self::SERVICE_UNHEALTHY => 'One or more services are unavailable',
            self::INTERNAL_ERROR => 'An unexpected error occurred',
            self::BAD_REQUEST => 'Invalid request',
        };
    }

    /**
     * Check if this error should be cached for idempotency.
     *
     * CANONICAL SOURCE OF TRUTH for idempotency caching decisions.
     * Terminal errors (same result on retry) should be cached.
     * Transient errors (may succeed on retry) should NOT be cached.
     *
     * Per Requirement 3.4:
     * - Cache: 201 Created, 409 Conflict, 422 Validation Error
     * - Don't cache: 500 Internal, 429 Rate Limited
     *
     * @see \App\Enums\HttpStatus::shouldCacheForIdempotency() - Helper only
     */
    public function isCacheable(): bool
    {
        return match ($this) {
            self::EVENT_FULL, self::EVENT_NOT_AVAILABLE, self::RESERVATION_EXISTS, self::ALREADY_CANCELED,
            self::VALIDATION_ERROR, self::EVENT_NOT_FOUND, self::RESERVATION_NOT_FOUND,
            self::FORBIDDEN => true,

            // Transient errors - may succeed on retry
            self::RATE_LIMITED, self::SERVICE_UNHEALTHY, self::INTERNAL_ERROR,
            self::UNAUTHORIZED, self::BAD_REQUEST => false,
        };
    }
}
