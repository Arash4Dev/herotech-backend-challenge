<?php

namespace Tests\Unit\Services;

use App\Enums\EventStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\ReservationExistsException;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\User;
use App\Services\EventService;
use App\Services\ReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Test: RollbackSafetyTest
 *
 * Verifies that if INSERT fails with unique violation,
 * reserved_count is NOT left incremented (transaction rollback works).
 *
 * This is critical for Zero Oversell guarantee.
 */
class RollbackSafetyTest extends TestCase
{
    use RefreshDatabase;

    private ReservationService $service;

    private EventService $eventService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eventService = new EventService;
        $this->service = new ReservationService($this->eventService);
    }

    /**
     * Test: RollbackSafetyTest
     *
     * Scenario: Simulate a race condition where unique violation occurs.
     * The reserved_count should NOT be left incremented after rollback.
     */
    public function test_rollback_safety_on_unique_violation(): void
    {
        // Arrange
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        // First reservation succeeds
        $this->service->reserve($event->id, $user->id);

        $event->refresh();
        $countAfterFirst = $event->reserved_count;
        $this->assertEquals(1, $countAfterFirst);

        // Second reservation should fail with ReservationExistsException
        // and reserved_count should NOT change
        try {
            $this->service->reserve($event->id, $user->id);
            $this->fail('Expected ReservationExistsException was not thrown');
        } catch (ReservationExistsException $e) {
            // Expected
        }

        // Assert: reserved_count should still be 1 (not 2)
        $event->refresh();
        $this->assertEquals($countAfterFirst, $event->reserved_count);
        $this->assertEquals(1, $event->reserved_count);

        // Verify only 1 reservation exists
        $reservationCount = Reservation::where('event_id', $event->id)
            ->where('status', ReservationStatus::CONFIRMED)
            ->count();
        $this->assertEquals(1, $reservationCount);
    }

    /**
     * Test consistency after multiple failed attempts.
     */
    public function test_consistency_after_multiple_failed_attempts(): void
    {
        // Arrange
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        // First reservation succeeds
        $this->service->reserve($event->id, $user->id);

        // Try 5 more times - all should fail
        for ($i = 0; $i < 5; $i++) {
            try {
                $this->service->reserve($event->id, $user->id);
            } catch (ReservationExistsException $e) {
                // Expected
            }
        }

        // Assert: reserved_count should still be 1
        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);

        // Verify consistency invariant
        $actualConfirmed = Reservation::where('event_id', $event->id)
            ->where('status', ReservationStatus::CONFIRMED)
            ->count();
        $this->assertEquals($event->reserved_count, $actualConfirmed);
    }

    /**
     * Test that cancel rollback works correctly.
     */
    public function test_cancel_rollback_on_already_canceled(): void
    {
        // Arrange
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        $reservation = $this->service->reserve($event->id, $user->id);
        $this->service->cancel($reservation->id, $user->id);

        $event->refresh();
        $countAfterCancel = $event->reserved_count;
        $this->assertEquals(0, $countAfterCancel);

        // Try to cancel again - should fail
        try {
            $this->service->cancel($reservation->id, $user->id);
            $this->fail('Expected AlreadyCanceledException was not thrown');
        } catch (\App\Exceptions\AlreadyCanceledException $e) {
            // Expected
        }

        // Assert: reserved_count should still be 0 (no double-decrement)
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);
    }

    /**
     * Test transaction isolation - verify no partial state.
     */
    public function test_no_partial_state_on_failure(): void
    {
        // Arrange
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 1,
            'reserved_count' => 1, // Already full
            'status' => EventStatus::PUBLISHED,
        ]);

        $initialCount = $event->reserved_count;
        $initialReservations = Reservation::where('event_id', $event->id)->count();

        // Try to reserve - should fail
        try {
            $this->service->reserve($event->id, $user->id);
            $this->fail('Expected EventFullException was not thrown');
        } catch (\App\Exceptions\EventFullException $e) {
            // Expected
        }

        // Assert: No changes to database
        $event->refresh();
        $this->assertEquals($initialCount, $event->reserved_count);

        $finalReservations = Reservation::where('event_id', $event->id)->count();
        $this->assertEquals($initialReservations, $finalReservations);
    }
}
