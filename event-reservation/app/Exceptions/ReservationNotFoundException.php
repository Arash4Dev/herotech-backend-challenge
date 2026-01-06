<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;

/**
 * Thrown when reservation is not found.
 * HTTP 404 Not Found - RESERVATION_NOT_FOUND
 */
class ReservationNotFoundException extends DomainException
{
    public function __construct(
        int $reservationId,
        string $message = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct(
            $message ?: 'Reservation not found',
            ErrorCode::RESERVATION_NOT_FOUND,
            $previous
        );

        $this->details = ['reservation_id' => $reservationId];
    }
}
