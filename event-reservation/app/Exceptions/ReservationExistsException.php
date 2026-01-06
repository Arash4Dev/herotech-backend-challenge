<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;

/**
 * Thrown when user already has an active reservation for the event.
 * HTTP 409 Conflict - RESERVATION_EXISTS
 */
class ReservationExistsException extends DomainException
{
    public function __construct(
        int $eventId,
        int $userId,
        string $message = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct(
            $message ?: 'You already have a reservation for this event',
            ErrorCode::RESERVATION_EXISTS,
            $previous
        );

        $this->details = [
            'event_id' => $eventId,
            'user_id' => $userId,
        ];
    }
}
