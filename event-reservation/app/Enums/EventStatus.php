<?php

namespace App\Enums;

/**
 * Event status enum.
 *
 * PUBLISHED: Event is visible and accepting reservations
 * CANCELED: Event has been canceled (reserved for future use)
 *
 * Note: DRAFT is intentionally NOT included per ADR-5 (scope simplification).
 * In this challenge, events are created directly as PUBLISHED.
 */
enum EventStatus: string
{
    case PUBLISHED = 'PUBLISHED';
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
            self::PUBLISHED => 'Published',
            self::CANCELED => 'Canceled',
        };
    }
}
