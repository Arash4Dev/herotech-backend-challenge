<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;

/**
 * Exception thrown when an event is not found.
 * HTTP 404 Not Found - EVENT_NOT_FOUND
 */
class EventNotFoundException extends DomainException
{
    public function __construct(
        int $eventId,
        string $message = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct(
            $message ?: 'Event not found',
            ErrorCode::EVENT_NOT_FOUND,
            $previous
        );

        $this->details = ['event_id' => $eventId];
    }
}
