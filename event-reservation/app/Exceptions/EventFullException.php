<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;

/**
 * Thrown when attempting to reserve a spot in a full event.
 * HTTP 409 Conflict - EVENT_FULL
 */
class EventFullException extends DomainException
{
    public function __construct(
        int $eventId,
        string $message = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct(
            $message ?: 'Event is at full capacity',
            ErrorCode::EVENT_FULL,
            $previous
        );

        $this->details = ['event_id' => $eventId];
    }
}
