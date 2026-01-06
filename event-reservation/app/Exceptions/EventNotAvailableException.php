<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;

/**
 * Thrown when attempting to reserve an event that is not available (not PUBLISHED).
 * HTTP 409 Conflict - EVENT_NOT_AVAILABLE
 */
class EventNotAvailableException extends DomainException
{
    public function __construct(
        int $eventId,
        string $status,
        string $message = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct(
            $message ?: "Event is not available for reservations (status: {$status})",
            ErrorCode::EVENT_NOT_AVAILABLE,
            $previous
        );

        $this->details = [
            'event_id' => $eventId,
            'event_status' => $status,
        ];
    }
}
