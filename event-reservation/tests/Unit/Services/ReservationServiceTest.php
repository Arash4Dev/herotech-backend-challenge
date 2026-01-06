<?php

namespace Tests\Unit\Services;

use App\Enums\EventStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\AlreadyCanceledException;
use App\Exceptions\EventFullException;
use App\Exceptions\EventNotFoundException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\ReservationExistsException;
use App\Exceptions\ReservationNotFoundException;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\User;
use App\Services\EventService;
use App\Services\ReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Unit tests for ReservationService.
 *
 * Tests the Zero Oversell guarantee and Anti-Double-Decrement logic.
 *
 * @see Requirements 2.1-2.4, 5.1-5.4
 */
class ReservationServiceTest extends TestCase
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

    // ========================================
    // RESERVE HAPPY PATH TESTS
    // ========================================

    /**
     * Test: ReserveHappyPathTest
     * ظرفیت کافی ⇒ 201 و reserved_count++
     */
    public function test_reserve_happy_path_creates_reservation_and_increments_count(): void
    {
        // Arrange
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        // Act
        $reservation = $this->service->reserve($event->id, $user->id);

        // Assert
        $this->assertInstanceOf(Reservation::class, $reservation);
        $this->assertEquals($event->id, $reservation->event_id);
        $this->assertEquals($user->id, $reservation->user_id);
        $this->assertEquals(ReservationStatus::CONFIRMED, $reservation->status);
        $this->assertNull($reservation->canceled_at);

        // Verify reserved_count incremented
        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);
    }

    /**
     * Test multiple users can reserve until capacity is reached.
     */
    public function test_reserve_multiple_users_until_capacity(): void
    {
        // Arrange
        $event = Event::factory()->create([
            'capacity' => 3,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        $users = User::factory()->count(3)->create();

        // Act
        foreach ($users as $user) {
            $this->service->reserve($event->id, $user->id);
        }

        // Assert
        $event->refresh();
        $this->assertEquals(3, $event->reserved_count);
        $this->assertEquals(3, Reservation::where('event_id', $event->id)
            ->where('status', ReservationStatus::CONFIRMED)
            ->count());
    }

    // ========================================
    // RESERVE FULL EVENT TESTS
    // ========================================

    /**
     * Test: ReserveFullEventTest
     * ظرفیت پر ⇒ 409 EVENT_FULL و reserved_count تغییر نکند
     */
    public function test_reserve_full_event_throws_event_full_exception(): void
    {
        // Arrange
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 2,
            'reserved_count' => 2, // Already full
            'status' => EventStatus::PUBLISHED,
        ]);

        // Act & Assert
        $this->expectException(EventFullException::class);

        try {
            $this->service->reserve($event->id, $user->id);
        } finally {
            // Verify reserved_count unchanged
            $event->refresh();
            $this->assertEquals(2, $event->reserved_count);
        }
    }

    /**
     * Test reserve fails when event reaches capacity during reservation.
     */
    public function test_reserve_fails_when_last_spot_taken(): void
    {
        // Arrange
        $event = Event::factory()->create([
            'capacity' => 1,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        // First user takes the last spot
        $this->service->reserve($event->id, $user1->id);

        // Act & Assert - Second user should fail
        $this->expectException(EventFullException::class);

        try {
            $this->service->reserve($event->id, $user2->id);
        } finally {
            $event->refresh();
            $this->assertEquals(1, $event->reserved_count);
        }
    }

    // ========================================
    // RESERVE DUPLICATE SAME USER TESTS
    // ========================================

    /**
     * Test: ReserveDuplicateSameUserTest
     * دوباره رزرو ⇒ 409 RESERVATION_EXISTS و reserved_count تغییر نکند
     */
    public function test_reserve_duplicate_same_user_throws_reservation_exists(): void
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
        $initialCount = $event->reserved_count;

        // Act & Assert - Second reservation should fail
        $this->expectException(ReservationExistsException::class);

        try {
            $this->service->reserve($event->id, $user->id);
        } finally {
            // Verify reserved_count unchanged
            $event->refresh();
            $this->assertEquals($initialCount, $event->reserved_count);
        }
    }

    // ========================================
    // REACTIVATE CANCELED RESERVATION TESTS
    // ========================================

    /**
     * Test reactivating a canceled reservation.
     */
    public function test_reserve_reactivates_canceled_reservation(): void
    {
        // Arrange
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        // Create and cancel a reservation
        $reservation = $this->service->reserve($event->id, $user->id);
        $this->service->cancel($reservation->id, $user->id);

        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);

        // Act - Reactivate
        $reactivated = $this->service->reserve($event->id, $user->id);

        // Assert
        $this->assertEquals(ReservationStatus::CONFIRMED, $reactivated->status);
        $this->assertNull($reactivated->canceled_at);

        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);

        // Should be same reservation record (reactivated, not new)
        $this->assertEquals($reservation->id, $reactivated->id);
    }

    // ========================================
    // CANCEL HAPPY PATH TESTS
    // ========================================

    /**
     * Test: CancelHappyPathTest
     * CONFIRMED→CANCELED و reserved_count--
     */
    public function test_cancel_happy_path_cancels_and_decrements_count(): void
    {
        // Arrange
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        $reservation = $this->service->reserve($event->id, $user->id);
        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);

        // Act
        $canceled = $this->service->cancel($reservation->id, $user->id);

        // Assert
        $this->assertEquals(ReservationStatus::CANCELED, $canceled->status);
        $this->assertNotNull($canceled->canceled_at);

        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);
    }

    // ========================================
    // CANCEL ALREADY CANCELED TESTS
    // ========================================

    /**
     * Test: CancelAlreadyCanceledTest
     * دوباره cancel ⇒ 409 ALREADY_CANCELED و reserved_count تغییر نکند
     */
    public function test_cancel_already_canceled_throws_already_canceled(): void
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
        $countAfterFirstCancel = $event->reserved_count;

        // Act & Assert
        $this->expectException(AlreadyCanceledException::class);

        try {
            $this->service->cancel($reservation->id, $user->id);
        } finally {
            // Verify reserved_count unchanged (no double-decrement)
            $event->refresh();
            $this->assertEquals($countAfterFirstCancel, $event->reserved_count);
        }
    }

    // ========================================
    // CANCEL AUTHORIZATION TESTS
    // ========================================

    /**
     * Test cancel fails for non-owner.
     */
    public function test_cancel_by_non_owner_throws_forbidden(): void
    {
        // Arrange
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        $reservation = $this->service->reserve($event->id, $owner->id);

        // Act & Assert
        $this->expectException(ForbiddenException::class);
        $this->service->cancel($reservation->id, $otherUser->id);
    }

    /**
     * Test cancel fails for non-existent reservation.
     */
    public function test_cancel_non_existent_throws_not_found(): void
    {
        // Arrange
        $user = User::factory()->create();

        // Act & Assert
        $this->expectException(ReservationNotFoundException::class);
        $this->service->cancel(99999, $user->id);
    }

    // ========================================
    // EVENT NOT FOUND TESTS
    // ========================================

    /**
     * Test reserve fails for non-existent event.
     */
    public function test_reserve_non_existent_event_throws_not_found(): void
    {
        // Arrange
        $user = User::factory()->create();

        // Act & Assert
        $this->expectException(EventNotFoundException::class);
        $this->service->reserve(99999, $user->id);
    }

    // ========================================
    // CONSISTENCY INVARIANT TESTS
    // ========================================

    /**
     * Test: Consistency Invariant
     * reserved_count == COUNT(CONFIRMED reservations)
     */
    public function test_consistency_invariant_after_operations(): void
    {
        // Arrange
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        $users = User::factory()->count(5)->create();
        $reservations = [];

        // Create 5 reservations
        foreach ($users as $user) {
            $reservations[] = $this->service->reserve($event->id, $user->id);
        }

        // Cancel 2 reservations
        $this->service->cancel($reservations[0]->id, $users[0]->id);
        $this->service->cancel($reservations[2]->id, $users[2]->id);

        // Reactivate 1 reservation
        $this->service->reserve($event->id, $users[0]->id);

        // Assert consistency
        $event->refresh();
        $actualConfirmed = Reservation::where('event_id', $event->id)
            ->where('status', ReservationStatus::CONFIRMED)
            ->count();

        $this->assertEquals($actualConfirmed, $event->reserved_count);
        $this->assertEquals(4, $event->reserved_count); // 5 - 2 + 1 = 4
    }

    // ========================================
    // GET USER RESERVATIONS TESTS
    // ========================================

    /**
     * Test get user reservations returns only user's reservations.
     */
    public function test_get_user_reservations_returns_only_users_reservations(): void
    {
        // Arrange
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        $this->service->reserve($event->id, $user1->id);
        $this->service->reserve($event->id, $user2->id);

        // Act
        $user1Reservations = $this->service->getUserReservations($user1->id);

        // Assert
        $this->assertEquals(1, $user1Reservations->total());
        $this->assertEquals($user1->id, $user1Reservations->first()->user_id);
    }

    /**
     * Test get user reservations with status filter.
     */
    public function test_get_user_reservations_with_status_filter(): void
    {
        // Arrange
        $user = User::factory()->create();
        $event1 = Event::factory()->create(['capacity' => 10, 'reserved_count' => 0]);
        $event2 = Event::factory()->create(['capacity' => 10, 'reserved_count' => 0]);

        $res1 = $this->service->reserve($event1->id, $user->id);
        $this->service->reserve($event2->id, $user->id);
        $this->service->cancel($res1->id, $user->id);

        // Act
        $confirmed = $this->service->getUserReservations($user->id, 'confirmed');
        $canceled = $this->service->getUserReservations($user->id, 'canceled');

        // Assert
        $this->assertEquals(1, $confirmed->total());
        $this->assertEquals(1, $canceled->total());
    }

    // ========================================
    // EVENT NOT AVAILABLE TESTS (Separate from EVENT_FULL)
    // ========================================

    // Note: EventNotAvailable test skipped - requires EventStatus enum to have DRAFT value
    // In current scope, only PUBLISHED status is used per ADR-5
    // The guard exists in ReservationService for future extensibility

    // ========================================
    // REACTIVATE DETAILED TESTS
    // ========================================

    /**
     * Test reactivate verifies reserved_count is correctly incremented.
     * Detailed test for reactivation scenario per reviewer requirements.
     */
    public function test_reactivate_increments_reserved_count_correctly(): void
    {
        // Arrange
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        // Create reservation
        $reservation = $this->service->reserve($event->id, $user->id);
        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);

        // Cancel reservation
        $this->service->cancel($reservation->id, $user->id);
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);

        // Reactivate reservation
        $reactivated = $this->service->reserve($event->id, $user->id);

        // Assert: Same record reactivated
        $this->assertEquals($reservation->id, $reactivated->id);

        // Assert: Status is CONFIRMED
        $this->assertEquals(ReservationStatus::CONFIRMED, $reactivated->status);

        // Assert: canceled_at is null
        $this->assertNull($reactivated->canceled_at);

        // Assert: reserved_count incremented correctly
        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);
    }

    // ========================================
    // CANCEL DETAILED TESTS (404 vs ALREADY_CANCELED)
    // ========================================

    /**
     * Test cancel returns 404 for non-existent reservation (separate from ALREADY_CANCELED).
     */
    public function test_cancel_non_existent_returns_not_found_not_already_canceled(): void
    {
        // Arrange
        $user = User::factory()->create();

        // Act & Assert: Should throw ReservationNotFoundException, NOT AlreadyCanceledException
        try {
            $this->service->cancel(99999, $user->id);
            $this->fail('Expected ReservationNotFoundException');
        } catch (ReservationNotFoundException $e) {
            // Correct exception type - just verify it's the right exception
            $this->assertInstanceOf(ReservationNotFoundException::class, $e);
        } catch (AlreadyCanceledException $e) {
            $this->fail('Should throw ReservationNotFoundException, not AlreadyCanceledException');
        }
    }

    /**
     * Test cancel returns ALREADY_CANCELED for existing but canceled reservation.
     */
    public function test_cancel_existing_canceled_returns_already_canceled(): void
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

        // Act & Assert: Should throw AlreadyCanceledException
        try {
            $this->service->cancel($reservation->id, $user->id);
            $this->fail('Expected AlreadyCanceledException');
        } catch (AlreadyCanceledException $e) {
            // Correct exception type
            $this->assertInstanceOf(AlreadyCanceledException::class, $e);
        } catch (ReservationNotFoundException $e) {
            $this->fail('Should throw AlreadyCanceledException, not ReservationNotFoundException');
        }
    }
}
