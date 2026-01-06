<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Task 16.6: ConcurrencyTest - Simulated concurrent operations.
 *
 * These tests verify the system's behavior under concurrent-like conditions
 * using Laravel's test client. For TRUE parallel HTTP tests, see ConcurrencyHttpTest.
 *
 * @see Requirements 2.2, 2.3, 2.4
 * @see Property 2: Consistency Invariant
 */
class ConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that capacity is enforced correctly.
     *
     * Scenario:
     * - Event with capacity 10
     * - 15 different users try to reserve sequentially
     * - Expected: exactly 10 succeed (201), exactly 5 get EVENT_FULL (409)
     */
    public function test_capacity_enforcement_sequential(): void
    {
        // Create event with capacity 10
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
        ]);

        // Create 15 users
        $users = User::factory()->count(15)->create();

        $successCount = 0;
        $eventFullCount = 0;

        foreach ($users as $user) {
            $response = $this->actingAs($user)
                ->postJson("/api/v1/events/{$event->id}/reservations");

            if ($response->status() === 201) {
                $successCount++;
            } elseif ($response->status() === 409) {
                $response->assertJson([
                    'error' => ['code' => 'EVENT_FULL'],
                ]);
                $eventFullCount++;
            }
        }

        $this->assertEquals(10, $successCount, 'Exactly 10 requests should succeed');
        $this->assertEquals(5, $eventFullCount, 'Exactly 5 requests should get EVENT_FULL');

        // Verify database state
        $event->refresh();
        $this->assertEquals(10, $event->reserved_count);

        $confirmedCount = Reservation::where('event_id', $event->id)
            ->where('status', ReservationStatus::CONFIRMED)
            ->count();
        $this->assertEquals(10, $confirmedCount);
    }

    /**
     * Test same user cannot reserve twice.
     *
     * Scenario:
     * - Event with capacity 10
     * - Same user tries to reserve twice
     * - Expected: 1 success (201), 1 RESERVATION_EXISTS (409)
     */
    public function test_same_user_cannot_reserve_twice(): void
    {
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
        ]);

        $user = User::factory()->create();

        // First request - should succeed
        $response1 = $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations");
        $response1->assertStatus(201);

        // Second request - should fail
        $response2 = $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations");
        $response2->assertStatus(409);
        $response2->assertJson([
            'error' => ['code' => 'RESERVATION_EXISTS'],
        ]);

        // Verify database state
        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);

        $reservationCount = Reservation::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->count();
        $this->assertEquals(1, $reservationCount);
    }

    /**
     * Test consistency invariant after multiple operations.
     *
     * Property 2: Consistency Invariant
     * For all events: reserved_count == COUNT(CONFIRMED reservations)
     */
    public function test_consistency_invariant_after_operations(): void
    {
        $event = Event::factory()->create([
            'capacity' => 20,
            'reserved_count' => 0,
        ]);

        // Create 30 users and have them all try to reserve
        $users = User::factory()->count(30)->create();

        foreach ($users as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/events/{$event->id}/reservations");
        }

        // Verify consistency
        $event->refresh();
        $confirmedCount = Reservation::where('event_id', $event->id)
            ->where('status', ReservationStatus::CONFIRMED)
            ->count();

        $this->assertEquals(
            $event->reserved_count,
            $confirmedCount,
            'reserved_count must equal COUNT(CONFIRMED reservations)'
        );

        // Run consistency command
        $exitCode = Artisan::call('reservations:verify-consistency');
        $this->assertEquals(0, $exitCode, 'Consistency check should pass');
    }

    /**
     * Test reactivation of canceled reservation.
     *
     * Scenario:
     * - User reserves, then cancels
     * - User reserves again
     * - Expected: reservation is reactivated, reserved_count is correct
     */
    public function test_reactivation_of_canceled_reservation(): void
    {
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
        ]);

        $user = User::factory()->create();

        // First reservation
        $response1 = $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations");
        $response1->assertStatus(201);
        $reservationId = $response1->json('data.id');

        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);

        // Cancel
        $response2 = $this->actingAs($user)
            ->postJson("/api/v1/reservations/{$reservationId}/cancel");
        $response2->assertStatus(200);

        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);

        // Reserve again (reactivation)
        $response3 = $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations");
        $response3->assertStatus(201);

        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);

        // Should be same reservation ID (reactivated)
        $this->assertEquals($reservationId, $response3->json('data.id'));
    }
}
