<?php

namespace App\Services;

use App\Enums\EventStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\AlreadyCanceledException;
use App\Exceptions\EventFullException;
use App\Exceptions\EventNotAvailableException;
use App\Exceptions\EventNotFoundException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\ReservationExistsException;
use App\Exceptions\ReservationNotFoundException;
use App\Models\Event;
use App\Models\Reservation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Service for managing reservations.
 *
 * CRITICAL: This service implements the Zero Oversell guarantee.
 * All reservation operations use database transactions with proper locking.
 *
 * @see Requirements 2.1-2.4, 4.1-4.4, 5.1-5.4
 */
class ReservationService
{
    /**
     * Maximum items per page for pagination.
     */
    private const MAX_PER_PAGE = 100;

    /**
     * Maximum retry attempts for deadlock/lock timeout.
     */
    private const MAX_RETRY_ATTEMPTS = 3;

    public function __construct(
        private readonly EventService $eventService
    ) {}

    /**
     * Create or reactivate a reservation.
     *
     * CRITICAL: Zero Oversell Implementation
     * All state transitions are inside a single DB transaction to guarantee zero-oversell.
     *
     * Transaction flow:
     * 1. SELECT FOR UPDATE event (lock row, verify exists and PUBLISHED)
     * 2. SELECT FOR UPDATE existing reservation (lock row)
     * 3. If CONFIRMED → throw ReservationExistsException
     * 4. Atomic increment reserved_count (fails if full or not PUBLISHED)
     * 5. If CANCELED → reactivate, else INSERT new
     * 6. Catch unique violation → map to ReservationExistsException
     *
     * @throws EventNotFoundException If event not found
     * @throws EventNotAvailableException If event is not PUBLISHED
     * @throws EventFullException If event is at capacity
     * @throws ReservationExistsException If user already has active reservation
     */
    public function reserve(int $eventId, int $userId): Reservation
    {
        return $this->executeWithRetry(function () use ($eventId, $userId): Reservation {
            // All state transitions are inside a single DB transaction to guarantee zero-oversell.
            return DB::transaction(function () use ($eventId, $userId): Reservation {
                // Step 1: Verify event exists with FOR UPDATE lock
                $event = Event::where('id', $eventId)
                    ->lockForUpdate()
                    ->first();

                if ($event === null) {
                    throw new EventNotFoundException($eventId);
                }

                // Step 2: Verify event is PUBLISHED (separate from EVENT_FULL)
                if ($event->status !== EventStatus::PUBLISHED) {
                    throw new EventNotAvailableException($eventId, $event->status->value);
                }

                // Step 3: Check for existing reservation with FOR UPDATE lock
                /** @var Reservation|null $existing */
                $existing = Reservation::where('event_id', $eventId)
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->first();

                // If CONFIRMED reservation exists → throw exception
                if ($existing !== null && $existing->status === ReservationStatus::CONFIRMED) {
                    throw new ReservationExistsException($eventId, $userId);
                }

                // Step 4: Atomic capacity increment
                // This is the CORE of Zero Oversell guarantee
                $incremented = $this->eventService->incrementReservedCount($eventId);

                if (! $incremented) {
                    throw new EventFullException($eventId);
                }

                // Step 5: Reactivate or Insert
                try {
                    if ($existing !== null && $existing->status === ReservationStatus::CANCELED) {
                        // Reactivate canceled reservation
                        $existing->status = ReservationStatus::CONFIRMED;
                        $existing->canceled_at = null;
                        $existing->save();

                        return $existing->fresh() ?? $existing;
                    }

                    // Create new reservation
                    return Reservation::create([
                        'event_id' => $eventId,
                        'user_id' => $userId,
                        'status' => ReservationStatus::CONFIRMED,
                    ]);
                } catch (QueryException $e) {
                    // Handle unique constraint violation (race condition edge case)
                    // MySQL error 1062: Duplicate entry
                    if (isset($e->errorInfo[1]) && $e->errorInfo[1] === 1062) {
                        // Transaction will rollback, reverting the increment
                        throw new ReservationExistsException($eventId, $userId);
                    }

                    throw $e;
                }
            });
        });
    }

    /**
     * Cancel a reservation.
     *
     * CRITICAL: Anti-Double-Decrement Implementation
     * All state transitions are inside a single DB transaction to guarantee consistency.
     *
     * Flow:
     * 1. Fetch reservation and validate ownership/status
     * 2. Guarded UPDATE: SET status='CANCELED' WHERE status='CONFIRMED'
     * 3. If affected=0 → race condition, already canceled
     * 4. Guarded decrement reserved_count
     * 5. If decrement fails → log critical (inconsistency)
     *
     * @throws ReservationNotFoundException If reservation not found
     * @throws ForbiddenException If user doesn't own the reservation
     * @throws AlreadyCanceledException If reservation is already canceled
     */
    public function cancel(int $reservationId, int $userId): Reservation
    {
        return $this->executeWithRetry(function () use ($reservationId, $userId): Reservation {
            // Step 1: Fetch and validate (outside transaction for proper error messages)
            /** @var Reservation|null $reservation */
            $reservation = Reservation::find($reservationId);

            if ($reservation === null) {
                throw new ReservationNotFoundException($reservationId);
            }

            if ($reservation->user_id !== $userId) {
                throw new ForbiddenException;
            }

            if ($reservation->status === ReservationStatus::CANCELED) {
                throw new AlreadyCanceledException($reservationId);
            }

            // All state transitions are inside a single DB transaction to guarantee consistency.
            return DB::transaction(function () use ($reservation, $reservationId): Reservation {
                // Step 2: Guarded transition update
                // This prevents double-cancel race condition
                // Use CURRENT_TIMESTAMP for SQLite compatibility (NOW() is MySQL-only)
                $affected = DB::update(
                    'UPDATE reservations SET status = ?, canceled_at = CURRENT_TIMESTAMP WHERE id = ? AND status = ?',
                    [ReservationStatus::CANCELED->value, $reservationId, ReservationStatus::CONFIRMED->value]
                );

                if ($affected === 0) {
                    // Race condition: status changed between SELECT and UPDATE
                    throw new AlreadyCanceledException($reservationId);
                }

                // Step 3: Guarded decrement
                $decremented = $this->eventService->decrementReservedCount($reservation->event_id);

                if (! $decremented) {
                    // CRITICAL: Inconsistency detected
                    // Cancel succeeded but decrement failed (reserved_count was 0)
                    // Log critical but still commit the cancel
                    Log::critical('Inconsistency detected: cancel succeeded but decrement failed', [
                        'reservation_id' => $reservationId,
                        'event_id' => $reservation->event_id,
                        'user_id' => $reservation->user_id,
                    ]);
                }

                // Refresh and return
                return $reservation->fresh() ?? $reservation;
            });
        });
    }

    /**
     * Get user's reservations with optional status filter.
     *
     * @param  int  $userId  User ID
     * @param  string|null  $status  Optional status filter (confirmed/canceled)
     * @param  int  $perPage  Items per page (max 100)
     */
    public function getUserReservations(int $userId, ?string $status = null, int $perPage = 15): LengthAwarePaginator
    {
        // Enforce max perPage
        $perPage = min($perPage, self::MAX_PER_PAGE);

        $query = Reservation::where('user_id', $userId)
            ->with('event')
            ->orderBy('created_at', 'desc');

        // Apply status filter
        if ($status !== null) {
            $statusEnum = ReservationStatus::tryFrom(strtoupper($status));
            if ($statusEnum !== null) {
                $query->where('status', $statusEnum);
            }
        }

        return $query->paginate($perPage);
    }

    /**
     * Find a reservation by ID.
     *
     * @throws ReservationNotFoundException If reservation not found
     */
    public function findById(int $id): Reservation
    {
        $reservation = Reservation::find($id);

        if ($reservation === null) {
            throw new ReservationNotFoundException($id);
        }

        return $reservation;
    }

    /**
     * Execute operation with retry for deadlock/lock timeout.
     *
     * Implements bounded retry (max 3 attempts) with jitter backoff.
     * Handles MySQL deadlock (error 1213) and lock wait timeout (error 1205).
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     *
     * @throws \Throwable
     */
    private function executeWithRetry(callable $operation): mixed
    {
        $attempt = 0;

        while (true) {
            try {
                return $operation();
            } catch (QueryException $e) {
                $attempt++;

                if ($attempt >= self::MAX_RETRY_ATTEMPTS || ! $this->isRetryableError($e)) {
                    throw $e;
                }

                // Jitter backoff: 50-150ms, 100-300ms, 200-600ms
                $baseDelay = 50 * (2 ** ($attempt - 1));
                $jitter = random_int(0, $baseDelay);
                usleep(($baseDelay + $jitter) * 1000);

                Log::warning('Retrying reservation operation due to lock contention', [
                    'attempt' => $attempt,
                    'error_code' => $e->errorInfo[1] ?? 'unknown',
                    'max_attempts' => self::MAX_RETRY_ATTEMPTS,
                ]);
            }
        }
    }

    /**
     * Check if error is retryable (deadlock or lock timeout).
     */
    private function isRetryableError(QueryException $e): bool
    {
        $errorCode = $e->errorInfo[1] ?? 0;

        // MySQL deadlock (1213) or lock wait timeout (1205)
        return in_array($errorCode, [1213, 1205], true);
    }
}
