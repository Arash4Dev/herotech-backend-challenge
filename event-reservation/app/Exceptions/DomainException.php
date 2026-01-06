<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Exception;

/**
 * Base class for all domain exceptions.
 *
 * Provides consistent error code and HTTP status mapping.
 */
abstract class DomainException extends Exception
{
    /**
     * Additional details for the error response.
     *
     * @var array<string, mixed>
     */
    protected array $details = [];

    public function __construct(
        string $message = '',
        protected ErrorCode $errorCode = ErrorCode::INTERNAL_ERROR,
        ?\Throwable $previous = null
    ) {
        parent::__construct(
            $message ?: $errorCode->defaultMessage(),
            $errorCode->httpStatus(),
            $previous
        );
    }

    /**
     * Get the error code enum.
     */
    public function getErrorCode(): ErrorCode
    {
        return $this->errorCode;
    }

    /**
     * Get the HTTP status code.
     */
    public function getHttpStatus(): int
    {
        return $this->errorCode->httpStatus();
    }

    /**
     * Get additional details for the error response.
     *
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }

    /**
     * Set additional details.
     *
     * @param  array<string, mixed>  $details
     */
    public function withDetails(array $details): static
    {
        $this->details = $details;

        return $this;
    }
}
