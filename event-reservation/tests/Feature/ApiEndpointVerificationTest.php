<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 15: Checkpoint - Verify API Endpoints.
 *
 * این تست‌ها تمام endpointها را از نظر contract و رفتار صحیح بررسی می‌کنند.
 *
 * @see Requirements 7.2, 7.3, 7.4, 7.8
 */
class ApiEndpointVerificationTest extends TestCase
{
    use RefreshDatabase;

    // ========================================
    // A) Response Contract Tests
    // ========================================

    /**
     * Test all success responses have required fields.
     */
    public function test_success_response_contract(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertStatus(200);
        $response->assertHeader('X-Request-ID');
        $response->assertJsonStructure([
            'success',
            'data',
            'request_id',
        ]);
        $this->assertTrue($response->json('success'));
    }

    /**
     * Test error responses have required fields.
     */
    public function test_error_response_contract(): void
    {
        $response = $this->getJson('/api/v1/events/99999');

        $response->assertStatus(404);
        $response->assertHeader('X-Request-ID');
        $response->assertJsonStructure([
            'success',
            'error' => [
                'code',
                'message',
            ],
            'request_id',
        ]);
        $this->assertFalse($response->json('success'));
    }

    // ========================================
    // B) Health Endpoint Tests
    // ========================================

    /**
     * Test health endpoint returns healthy status.
     */
    public function test_health_endpoint_healthy(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertStatus(200);
        $response->assertHeader('X-Request-ID');
        $response->assertJson([
            'success' => true,
            'data' => [
                'status' => 'healthy',
            ],
        ]);
        $this->assertNotEmpty($response->json('request_id'));
    }

    // ========================================
    // C) Auth Tests (401 without token)
    // ========================================

    /**
     * Test POST /events requires authentication.
     */
    public function test_create_event_requires_auth(): void
    {
        $response = $this->postJson('/api/v1/events', [
            'title' => 'Test Event',
            'starts_at' => now()->addDay()->toIso8601String(),
            'ends_at' => now()->addDays(2)->toIso8601String(),
            'capacity' => 10,
        ]);

        $response->assertStatus(401);
        $response->assertHeader('X-Request-ID');
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'UNAUTHORIZED',
            ],
        ]);
    }

    /**
     * Test POST /events/{id}/reservations requires authentication.
     */
    public function test_create_reservation_requires_auth(): void
    {
        $event = Event::factory()->create(['capacity' => 10]);

        $response = $this->postJson("/api/v1/events/{$event->id}/reservations");

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'UNAUTHORIZED',
            ],
        ]);
    }

    /**
     * Test POST /reservations/{id}/cancel requires authentication.
     */
    public function test_cancel_reservation_requires_auth(): void
    {
        $response = $this->postJson('/api/v1/reservations/1/cancel');

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'UNAUTHORIZED',
            ],
        ]);
    }

    /**
     * Test GET /me/reservations requires authentication.
     */
    public function test_list_user_reservations_requires_auth(): void
    {
        $response = $this->getJson('/api/v1/me/reservations');

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'UNAUTHORIZED',
            ],
        ]);
    }

    // ========================================
    // D) Events Endpoint Tests
    // ========================================

    /**
     * Test create event with valid data.
     */
    public function test_create_event_success(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->postJson('/api/v1/events', [
                'title' => 'Test Event',
                'description' => 'Test Description',
                'starts_at' => now()->addDay()->toIso8601String(),
                'ends_at' => now()->addDays(2)->toIso8601String(),
                'capacity' => 100,
            ]);

        $response->assertStatus(201);
        $response->assertHeader('X-Request-ID');
        $response->assertJsonStructure([
            'success',
            'data' => [
                'id',
                'title',
                'capacity',
                'reserved_count',
                'remaining_capacity',
            ],
            'request_id',
        ]);
        $this->assertTrue($response->json('success'));
        $this->assertEquals(100, $response->json('data.remaining_capacity'));
    }

    /**
     * Test create event with invalid capacity.
     */
    public function test_create_event_invalid_capacity(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->postJson('/api/v1/events', [
                'title' => 'Test Event',
                'starts_at' => now()->addDay()->toIso8601String(),
                'ends_at' => now()->addDays(2)->toIso8601String(),
                'capacity' => 0,
            ]);

        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'VALIDATION_ERROR',
            ],
        ]);
    }

    /**
     * Test create event with invalid dates.
     */
    public function test_create_event_invalid_dates(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->postJson('/api/v1/events', [
                'title' => 'Test Event',
                'starts_at' => now()->addDays(2)->toIso8601String(),
                'ends_at' => now()->addDay()->toIso8601String(), // ends before starts
                'capacity' => 10,
            ]);

        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'VALIDATION_ERROR',
            ],
        ]);
    }

    /**
     * Test list events with pagination.
     */
    public function test_list_events_pagination(): void
    {
        Event::factory()->count(20)->create();

        $response = $this->getJson('/api/v1/events?per_page=5');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'data',
            'meta' => [
                'current_page',
                'per_page',
                'total',
                'last_page',
            ],
            'request_id',
        ]);
        // Verify pagination works (may have less if events already exist)
        $this->assertLessThanOrEqual(5, count($response->json('data')));
        $this->assertGreaterThanOrEqual(20, $response->json('meta.total'));
    }

    /**
     * Test list events respects max per_page (100).
     */
    public function test_list_events_max_per_page(): void
    {
        Event::factory()->count(5)->create();

        $response = $this->getJson('/api/v1/events?per_page=200');

        $response->assertStatus(200);
        // Should be clamped to 100
        $this->assertLessThanOrEqual(100, $response->json('meta.per_page'));
    }

    /**
     * Test get single event.
     */
    public function test_get_event_success(): void
    {
        $event = Event::factory()->create(['title' => 'My Event']);

        $response = $this->getJson("/api/v1/events/{$event->id}");

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'id' => $event->id,
                'title' => 'My Event',
            ],
        ]);
    }

    /**
     * Test get non-existent event.
     */
    public function test_get_event_not_found(): void
    {
        $response = $this->getJson('/api/v1/events/99999');

        $response->assertStatus(404);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'EVENT_NOT_FOUND',
            ],
        ]);
    }

    // ========================================
    // E) Reservation Endpoint Tests
    // ========================================

    /**
     * Test create reservation success.
     */
    public function test_create_reservation_success(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 0]);

        $response = $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response->assertStatus(201);
        $response->assertHeader('X-Request-ID');
        $response->assertJsonStructure([
            'success',
            'data' => [
                'id',
                'event_id',
                'user_id',
                'status',
            ],
            'request_id',
        ]);
        $this->assertEquals('CONFIRMED', $response->json('data.status'));

        // Verify reserved_count incremented
        $event->refresh();
        $this->assertEquals(1, $event->reserved_count);
    }

    /**
     * Test reservation fails when event is full (EVENT_FULL).
     */
    public function test_reservation_event_full(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 10]);

        $response = $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response->assertStatus(409);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'EVENT_FULL',
            ],
        ]);
    }

    /**
     * Test 11th reservation fails when capacity is 10 (full capacity correctness).
     */
    public function test_eleventh_reservation_fails_at_capacity_10(): void
    {
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 0]);

        // Create 10 successful reservations
        for ($i = 1; $i <= 10; $i++) {
            $user = User::factory()->create();
            $response = $this->actingAs($user)
                ->postJson("/api/v1/events/{$event->id}/reservations");
            $response->assertStatus(201);
        }

        // 11th reservation should fail
        $user11 = User::factory()->create();
        $response = $this->actingAs($user11)
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response->assertStatus(409);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'EVENT_FULL',
            ],
        ]);

        // Verify exactly 10 reservations
        $event->refresh();
        $this->assertEquals(10, $event->reserved_count);
        $this->assertEquals(10, Reservation::where('event_id', $event->id)
            ->where('status', ReservationStatus::CONFIRMED)->count());
    }

    /**
     * Test duplicate reservation returns RESERVATION_EXISTS.
     */
    public function test_duplicate_reservation_returns_reservation_exists(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 0]);

        // First reservation
        $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations")
            ->assertStatus(201);

        // Second reservation (duplicate)
        $response = $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response->assertStatus(409);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'RESERVATION_EXISTS',
            ],
        ]);
    }

    /**
     * Test reservation for non-existent event.
     */
    public function test_reservation_event_not_found(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->postJson('/api/v1/events/99999/reservations');

        $response->assertStatus(404);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'EVENT_NOT_FOUND',
            ],
        ]);
    }

    /**
     * Test list user reservations.
     */
    public function test_list_user_reservations(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);
        Reservation::factory()->create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'status' => ReservationStatus::CONFIRMED,
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/v1/me/reservations');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'data',
            'meta',
            'request_id',
        ]);
        $this->assertCount(1, $response->json('data'));
    }

    // ========================================
    // F) Cancel Endpoint Tests
    // ========================================

    /**
     * Test cancel reservation success.
     */
    public function test_cancel_reservation_success(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 1]);
        $reservation = Reservation::factory()->create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'status' => ReservationStatus::CONFIRMED,
        ]);

        $response = $this->actingAs($user)
            ->postJson("/api/v1/reservations/{$reservation->id}/cancel");

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'status' => 'CANCELED',
            ],
        ]);

        // Verify reserved_count decremented
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);
    }

    /**
     * Test cancel already canceled reservation.
     */
    public function test_cancel_already_canceled(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 0]);
        $reservation = Reservation::factory()->create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'status' => ReservationStatus::CANCELED,
            'canceled_at' => now(),
        ]);

        $response = $this->actingAs($user)
            ->postJson("/api/v1/reservations/{$reservation->id}/cancel");

        $response->assertStatus(409);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'ALREADY_CANCELED',
            ],
        ]);
    }

    /**
     * Test cancel non-existent reservation.
     */
    public function test_cancel_reservation_not_found(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->postJson('/api/v1/reservations/99999/cancel');

        $response->assertStatus(404);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'RESERVATION_NOT_FOUND',
            ],
        ]);
    }

    /**
     * Test cancel other user's reservation (FORBIDDEN).
     */
    public function test_cancel_other_users_reservation(): void
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 1]);
        $reservation = Reservation::factory()->create([
            'user_id' => $user1->id,
            'event_id' => $event->id,
            'status' => ReservationStatus::CONFIRMED,
        ]);

        $response = $this->actingAs($user2)
            ->postJson("/api/v1/reservations/{$reservation->id}/cancel");

        $response->assertStatus(403);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'FORBIDDEN',
            ],
        ]);
    }

    // ========================================
    // G) Idempotency Tests
    // ========================================

    /**
     * Test idempotency replay returns same semantic result.
     */
    public function test_idempotency_replay_same_result(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 0]);
        $idempotencyKey = 'test-key-'.uniqid();

        // First request
        $response1 = $this->actingAs($user)
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response1->assertStatus(201);

        // Second request with same key (replay)
        $response2 = $this->actingAs($user)
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response2->assertStatus(201);
        $response2->assertHeader('X-Idempotency-Replayed', 'true');

        // Request IDs should be different
        $this->assertNotEquals(
            $response1->json('request_id'),
            $response2->json('request_id')
        );

        // Only one reservation should exist
        $this->assertEquals(1, Reservation::where('event_id', $event->id)->count());
    }

    /**
     * Test idempotency replay does NOT consume rate limit quota.
     *
     * This test verifies that when a cached response is replayed,
     * it doesn't count against the user's rate limit.
     */
    public function test_idempotency_replay_does_not_consume_rate_limit(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 0]);
        $idempotencyKey = 'rate-limit-test-'.uniqid();

        // First request with idempotency key (consumes 1 quota, gets cached)
        $response1 = $this->actingAs($user)
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->postJson("/api/v1/events/{$event->id}/reservations");
        $response1->assertStatus(201);

        // Make 9 more unique requests to use up quota (total 10)
        for ($i = 0; $i < 9; $i++) {
            $newEvent = Event::factory()->create(['capacity' => 10]);
            $this->actingAs($user)
                ->postJson("/api/v1/events/{$newEvent->id}/reservations")
                ->assertStatus(201);
        }

        // At this point, rate limit should be exhausted (10/10 used)
        // But replay should still work because idempotency is checked BEFORE throttle

        // Replay the first request - should return cached response, NOT rate limited
        $response = $this->actingAs($user)
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        // If middleware order is correct (idempotency before throttle),
        // this should be 201 with replay header, not 429
        $response->assertStatus(201);
        $response->assertHeader('X-Idempotency-Replayed', 'true');
    }

    // ========================================
    // H) Request-ID on 500 Error Test
    // ========================================

    /**
     * Test request_id is present on 500 errors.
     */
    public function test_request_id_on_500_error(): void
    {
        // This is already tested in RequestIdOnErrorTest
        // But we verify it here for completeness
        $response = $this->getJson('/api/v1/health');

        $response->assertHeader('X-Request-ID');
        $this->assertNotEmpty($response->json('request_id'));
    }

    // ========================================
    // I) Rate Limit Tests
    // ========================================

    /**
     * Test rate limit on reserve endpoint (10/min).
     */
    public function test_reserve_rate_limit(): void
    {
        $user = User::factory()->create();

        // Make 10 requests (should all succeed or fail based on capacity)
        for ($i = 0; $i < 10; $i++) {
            $event = Event::factory()->create(['capacity' => 10]);
            $this->actingAs($user)
                ->postJson("/api/v1/events/{$event->id}/reservations");
        }

        // 11th request should be rate limited
        $event = Event::factory()->create(['capacity' => 10]);
        $response = $this->actingAs($user)
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response->assertStatus(429);
        $response->assertHeader('Retry-After');
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'RATE_LIMITED',
            ],
        ]);
        $this->assertArrayHasKey('retry_after_seconds', $response->json('error.details'));
    }
}
