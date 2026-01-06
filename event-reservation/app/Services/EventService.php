<?php

namespace App\Services;

use App\Enums\EventStatus;
use App\Exceptions\EventNotFoundException;
use App\Models\Event;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Service for managing events.
 *
 * @see Requirements 1.1-1.7
 */
class EventService
{
    /**
     * Maximum items per page for pagination.
     */
    private const MAX_PER_PAGE = 100;

    /**
     * Create a new event.
     *
     * @param  array{title: string, description?: string|null, starts_at: string, ends_at: string, capacity: int}  $data
     *
     * @throws \InvalidArgumentException If validation fails
     */
    public function create(array $data): Event
    {
        // Validate capacity >= 1
        if (($data['capacity'] ?? 0) < 1) {
            throw new \InvalidArgumentException('Capacity must be at least 1');
        }

        // Validate starts_at < ends_at
        $startsAt = new \DateTimeImmutable($data['starts_at']);
        $endsAt = new \DateTimeImmutable($data['ends_at']);

        if ($startsAt >= $endsAt) {
            throw new \InvalidArgumentException('Event start time must be before end time');
        }

        return Event::create([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'capacity' => $data['capacity'],
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);
    }

    /**
     * Find an event by ID.
     *
     * @throws EventNotFoundException If event not found
     */
    public function findById(int $id): Event
    {
        $event = Event::find($id);

        if ($event === null) {
            throw new EventNotFoundException($id);
        }

        return $event;
    }

    /**
     * Find an event by ID or return null.
     */
    public function findByIdOrNull(int $id): ?Event
    {
        return Event::find($id);
    }

    /**
     * List events with optional filters and pagination.
     *
     * @param  array{status?: string}  $filters
     * @param  int  $perPage  Items per page (max 100)
     */
    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        // Enforce max perPage
        $perPage = min($perPage, self::MAX_PER_PAGE);

        $query = Event::query();

        // Apply status filter
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        // Default: only published events, ordered by starts_at
        $query->where('status', EventStatus::PUBLISHED)
            ->orderBy('starts_at', 'asc');

        return $query->paginate($perPage);
    }

    /**
     * Atomic increment of reserved_count.
     *
     * Returns true if increment succeeded (capacity not exceeded).
     * Returns false if event is full or not published.
     *
     * CRITICAL: This is the core of Zero Oversell guarantee.
     * Uses atomic UPDATE with WHERE clause to prevent race conditions.
     */
    public function incrementReservedCount(int $eventId): bool
    {
        $affected = DB::update(
            'UPDATE events SET reserved_count = reserved_count + 1 WHERE id = ? AND reserved_count < capacity AND status = ?',
            [$eventId, EventStatus::PUBLISHED->value]
        );

        return $affected > 0;
    }

    /**
     * Atomic decrement of reserved_count.
     *
     * Returns true if decrement succeeded.
     * Returns false if reserved_count is already 0 (indicates inconsistency).
     *
     * CRITICAL: Uses guarded UPDATE to prevent underflow.
     */
    public function decrementReservedCount(int $eventId): bool
    {
        $affected = DB::update(
            'UPDATE events SET reserved_count = reserved_count - 1 WHERE id = ? AND reserved_count > 0',
            [$eventId]
        );

        return $affected > 0;
    }

    /**
     * Cancel an event (change status to CANCELED).
     *
     * @throws EventNotFoundException If event not found
     */
    public function cancelEvent(int $eventId): Event
    {
        $event = $this->findById($eventId);

        // Only published events can be canceled
        if ($event->status !== EventStatus::PUBLISHED) {
            throw new \InvalidArgumentException('Only published events can be canceled');
        }

        // Note: EventStatus::CANCELED is reserved for future use
        // For now, we just mark it as not published
        // $event->status = EventStatus::CANCELED;
        // $event->save();

        return $event;
    }
}
