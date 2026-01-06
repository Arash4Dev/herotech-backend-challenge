<?php

namespace App\Enums;

/**
 * HTTP Status codes used in the API.
 *
 * Canonical list per Requirement 7.6.
 * Provides a central reference for all HTTP status codes.
 */
enum HttpStatus: int
{
    case OK = 200;
    case CREATED = 201;
    case BAD_REQUEST = 400;
    case UNAUTHORIZED = 401;
    case FORBIDDEN = 403;
    case NOT_FOUND = 404;
    case CONFLICT = 409;
    case UNPROCESSABLE_ENTITY = 422;
    case TOO_MANY_REQUESTS = 429;
    case INTERNAL_SERVER_ERROR = 500;
    case SERVICE_UNAVAILABLE = 503;

    /**
     * Get the standard reason phrase.
     */
    public function reasonPhrase(): string
    {
        return match ($this) {
            self::OK => 'OK',
            self::CREATED => 'Created',
            self::BAD_REQUEST => 'Bad Request',
            self::UNAUTHORIZED => 'Unauthorized',
            self::FORBIDDEN => 'Forbidden',
            self::NOT_FOUND => 'Not Found',
            self::CONFLICT => 'Conflict',
            self::UNPROCESSABLE_ENTITY => 'Unprocessable Entity',
            self::TOO_MANY_REQUESTS => 'Too Many Requests',
            self::INTERNAL_SERVER_ERROR => 'Internal Server Error',
            self::SERVICE_UNAVAILABLE => 'Service Unavailable',
        };
    }

    /**
     * Check if this is a success status (2xx).
     */
    public function isSuccess(): bool
    {
        return $this->value >= 200 && $this->value < 300;
    }

    /**
     * Check if this is a client error (4xx).
     */
    public function isClientError(): bool
    {
        return $this->value >= 400 && $this->value < 500;
    }

    /**
     * Check if this is a server error (5xx).
     */
    public function isServerError(): bool
    {
        return $this->value >= 500;
    }

    /**
     * Check if response with this status should be cached for idempotency.
     *
     * NOTE: This is a HELPER method only. The CANONICAL source of truth
     * for idempotency caching is ErrorCode::isCacheable().
     *
     * This method provides a quick check based on HTTP status code,
     * but the actual caching decision should be made using ErrorCode.
     *
     * @see \App\Enums\ErrorCode::isCacheable() - Canonical source
     */
    public function shouldCacheForIdempotency(): bool
    {
        // General rule: 2xx success and 4xx client errors (except 429) are terminal
        // But the REAL decision is in ErrorCode::isCacheable()
        return match ($this) {
            self::CREATED, self::CONFLICT, self::UNPROCESSABLE_ENTITY,
            self::NOT_FOUND, self::FORBIDDEN => true,

            // Transient errors - may succeed on retry
            self::TOO_MANY_REQUESTS, self::INTERNAL_SERVER_ERROR,
            self::SERVICE_UNAVAILABLE, self::UNAUTHORIZED => false,

            default => false,
        };
    }
}
