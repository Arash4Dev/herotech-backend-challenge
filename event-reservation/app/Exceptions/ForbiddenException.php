<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;

/**
 * Exception thrown when user doesn't have permission for an action.
 */
class ForbiddenException extends DomainException
{
    public function __construct(
        string $message = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct(
            $message,
            ErrorCode::FORBIDDEN,
            $previous
        );
    }
}
