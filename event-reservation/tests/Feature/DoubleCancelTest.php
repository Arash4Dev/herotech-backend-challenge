<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 16.7: DoubleCancelTest - Anti-Double-Decrement Proof.
 *
 * These tests verify that canceling the same reservation twice
 * only decrements reserved_count once.
 *
 * For TRUE parallel HTTP tests, see ConcurrencyHttpTest.
 *
 * @see Requirements 5.2, 5.3
 * @see Property 5: Anti-Double-Decrement
 */
class DoubleCancelTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test sequential double cancel.
     *
     * Scenario:
     * - Create a CONFIRMED reservation
     * - Cancel once (success)
     * - Cancel again (ALREADY_CANCELED)
     * - reserved_count decremented exactly once
     */
    public function test_double_cancel_sequential(): void
    {
        // Create event with 1 reservation
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 1,
        ]);

        // Create user and reservation
        $user = User::factory()->create();

        $reservation = Reservation::factory()->create([
            'event_id' => $event->id,
            'user_id' => $user->id,
            'status' => ReservationStatus::CONFIRMED,
        ]);

        // First cancel - should succeed
        $response1 = $this->actingAs($user)
            ->postJson("/api/v1/reservations/{$reservation->id}/cancel");

        $response1->assertStatus(200);
        $response1->assertJson([
            'success' => true,
            'data' => [
                'status' => 'CANCELED',
            ],
        ]);

        // Verify reserved_count decremented
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);

        // Second cancel - should fail with ALREADY_CANCELED
        $response2 = $this->actingAs($user)
            ->postJson("/api/v1/reservations/{$reservation->id}/cancel");

        $response2->assertStatus(409);
        $response2->assertJson([
            'success' => false,
            'error' => [
                'code' => 'ALREADY_CANCELED',
            ],
        ]);

        // Verify reserved_count NOT decremented again (no underflow)
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count, 'reserved_count should still be 0 (no underflow)');
    }

    /**
     * Test no underflow on reserved_count.
     *
     * Property 5: Anti-Double-Decrement
     * reserved_count should never go below 0.
     */
    public function test_no_underflow_on_reserved_count(): void
    {
        // Create event with reserved_count = 0 (edge case)
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
        ]);

        // Create user and CANCELED reservation
        $user = User::factory()->create();

        $reservation = Reservation::factory()->create([
            'event_id' => $event->id,
            'user_id' => $user->id,
            'status' => ReservationStatus::CANCELED,
            'canceled_at' => now(),
        ]);

        // Try to cancel again
        $response = $this->actingAs($user)
            ->postJson("/api/v1/reservations/{$reservation->id}/cancel");

        $response->assertStatus(409);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'ALREADY_CANCELED',
            ],
        ]);

        // Verify reserved_count is still 0 (no underflow)
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count, 'reserved_count should remain 0 (no underflow)');
    }

    /**
     * Test cancel after reserve-cancel-reserve cycle.
     *
     * Scenario:
     * - User reserves, cancels, reserves again
     * - User cancels the reactivated reservation
     * - reserved_count should be 0
     */
    public function test_cancel_after_reactivation(): void
    {
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
        ]);

        $user = User::factory()->create();

        // Reserve
        $response1 = $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations");
        $response1->assertStatus(201);
        $reservationId = $response1->json('data.id');

        // Cancel
        $response2 = $this->actingAs($user)
            ->postJson("/api/v1/reservations/{$reservationId}/cancel");
        $response2->assertStatus(200);

        // Reserve again (reactivation)
        $response3 = $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations");
        $response3->assertStatus(201);

        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);

        // Cancel again
        $response4 = $this->actingAs($user)
            ->postJson("/api/v1/reservations/{$reservationId}/cancel");
        $response4->assertStatus(200);

        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);

        // Try to cancel again - should fail
        $response5 = $this->actingAs($user)
            ->postJson("/api/v1/reservations/{$reservationId}/cancel");
        $response5->assertStatus(409);
        $response5->assertJson([
            'error' => ['code' => 'ALREADY_CANCELED'],
        ]);

        // reserved_count should still be 0
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);
    }

    /**
     * Test multiple users cancel their own reservations.
     *
     * Scenario:
     * - 5 users each have a reservation
     * - Each user cancels their reservation
     * - reserved_count should be 0
     */
    public function test_multiple_users_cancel(): void
    {
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 5,
        ]);

        $users = User::factory()->count(5)->create();
        $reservations = [];

        foreach ($users as $user) {
            $reservations[] = Reservation::factory()->create([
                'event_id' => $event->id,
                'user_id' => $user->id,
                'status' => ReservationStatus::CONFIRMED,
            ]);
        }

        // Each user cancels their reservation
        foreach ($users as $index => $user) {
            $response = $this->actingAs($user)
                ->postJson("/api/v1/reservations/{$reservations[$index]->id}/cancel");
            $response->assertStatus(200);
        }

        // Verify reserved_count is 0
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);

        // Verify all reservations are CANCELED
        foreach ($reservations as $reservation) {
            $reservation->refresh();
            $this->assertEquals(ReservationStatus::CANCELED, $reservation->status);
        }
    }
}
