<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;

/**
 * Thrown when attempting to cancel an already canceled reservation.
 * HTTP 409 Conflict - ALREADY_CANCELED
 */
class AlreadyCanceledException extends DomainException
{
    public function __construct(
        int $reservationId,
        string $message = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct(
            $message ?: 'Reservation is already canceled',
            ErrorCode::ALREADY_CANCELED,
            $previous
        );

        $this->details = ['reservation_id' => $reservationId];
    }
}
