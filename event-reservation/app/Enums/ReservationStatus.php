<?php

namespace App\Enums;

/**
 * Reservation status enum.
 *
 * CONFIRMED: Active reservation
 * CANCELED: Reservation has been canceled by user
 */
enum ReservationStatus: string
{
    case CONFIRMED = 'CONFIRMED';
    case CANCELED = 'CANCELED';

    /**
     * Get all valid values as array.
     *
     * @return array<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Check if a string is a valid status.
     */
    public static function isValid(string $value): bool
    {
        return in_array($value, self::values(), true);
    }

    /**
     * Get human-readable label.
     */
    public function label(): string
    {
        return match ($this) {
            self::CONFIRMED => 'Confirmed',
            self::CANCELED => 'Canceled',
        };
    }

    /**
     * Check if this status represents an active reservation.
     */
    public function isActive(): bool
    {
        return $this === self::CONFIRMED;
    }
}
