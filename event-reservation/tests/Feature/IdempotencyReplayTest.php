<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use App\Services\IdempotencyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Test IdempotencyMiddleware replay behavior.
 *
 * @see Requirements 3.1-3.7
 */
class IdempotencyReplayTest extends TestCase
{
    use RefreshDatabase;

    private IdempotencyService $idempotencyService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->idempotencyService = app(IdempotencyService::class);

        // Register test route for reservation endpoint
        Route::post('/api/v1/events/{event}/reservations', function ($event) {
            $requestId = request()->attributes->get('request_id');

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => 1,
                    'event_id' => (int) $event,
                    'user_id' => auth()->id(),
                ],
                'request_id' => $requestId,
            ], 201)->header('X-Request-ID', $requestId);
        })->middleware(['api', 'auth:sanctum']);
    }

    /**
     * Test replay returns cached response with new request_id.
     */
    public function test_replay_returns_cached_response_with_new_request_id(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 0]);
        $idempotencyKey = 'test-key-'.uniqid();

        // Cache a response
        $cacheKey = $this->idempotencyService->getKey($user->id, $event->id, $idempotencyKey);
        $this->idempotencyService->cacheResponse($cacheKey, 201, [
            'success' => true,
            'data' => ['id' => 1, 'event_id' => $event->id, 'user_id' => $user->id],
        ]);

        // Request with cached key - should return cached response with new request_id
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $idempotencyKey,
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        // Verify replay header
        $response->assertHeader('X-Idempotency-Replayed', 'true');

        // Verify request_id is present
        $requestId = $response->headers->get('X-Request-ID');
        $this->assertNotEmpty($requestId);

        // Verify request_id in body matches header
        $this->assertEquals($requestId, $response->json('request_id'));
    }

    /**
     * Test replay header is present on cached response.
     */
    public function test_replay_header_is_present_on_cached_response(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);
        $idempotencyKey = 'replay-test-'.uniqid();

        // Cache a response
        $cacheKey = $this->idempotencyService->getKey($user->id, $event->id, $idempotencyKey);
        $this->idempotencyService->cacheResponse($cacheKey, 201, [
            'success' => true,
            'data' => ['id' => 1],
        ]);

        // Request with cached key
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $idempotencyKey,
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response->assertHeader('X-Idempotency-Replayed', 'true');
    }

    /**
     * Test request without idempotency key is processed normally.
     */
    public function test_request_without_idempotency_key_is_processed_normally(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);

        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        // Should not have replay header
        $this->assertNull($response->headers->get('X-Idempotency-Replayed'));
    }

    /**
     * Test invalid idempotency key format returns 400.
     */
    public function test_invalid_idempotency_key_format_returns_400(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);

        // Key with invalid characters
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => 'invalid key with spaces!@#',
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response->assertStatus(400);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'BAD_REQUEST',
            ],
        ]);
    }

    /**
     * Test idempotency key too long returns 400.
     */
    public function test_idempotency_key_too_long_returns_400(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);

        // Key longer than 256 characters
        $longKey = str_repeat('a', 257);

        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $longKey,
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response->assertStatus(400);
    }

    /**
     * Test idempotency key at max length (256) is accepted.
     */
    public function test_idempotency_key_at_max_length_is_accepted(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);

        $maxLengthKey = str_repeat('a', 256);

        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $maxLengthKey,
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        // Should not return 400 for key format
        $this->assertNotEquals(400, $response->status());
    }

    /**
     * Test different idempotency keys are processed separately.
     */
    public function test_different_idempotency_keys_are_processed_separately(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);

        $key1 = 'key-1-'.uniqid();
        $key2 = 'key-2-'.uniqid();

        // Cache response for key1
        $cacheKey1 = $this->idempotencyService->getKey($user->id, $event->id, $key1);
        $this->idempotencyService->cacheResponse($cacheKey1, 201, [
            'success' => true,
            'data' => ['id' => 1],
        ]);

        // Request with key1 - should be replay
        $response1 = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $key1,
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response1->assertHeader('X-Idempotency-Replayed', 'true');

        // Request with key2 - should NOT be replay
        $response2 = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $key2,
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $this->assertNull($response2->headers->get('X-Idempotency-Replayed'));
    }

    /**
     * Test idempotency only applies to reservation endpoint.
     */
    public function test_idempotency_only_applies_to_reservation_endpoint(): void
    {
        $response = $this->withHeaders([
            'Accept' => 'application/json',
            'Idempotency-Key' => 'test-key',
        ])->getJson('/api/v1/health');

        // Health endpoint should work normally, no idempotency processing
        $response->assertStatus(200);
        $this->assertNull($response->headers->get('X-Idempotency-Replayed'));
    }

    /**
     * Test cached 409 response is replayed correctly.
     */
    public function test_cached_409_response_is_replayed(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);
        $idempotencyKey = 'conflict-test-'.uniqid();

        // Cache a 409 response
        $cacheKey = $this->idempotencyService->getKey($user->id, $event->id, $idempotencyKey);
        $this->idempotencyService->cacheResponse($cacheKey, 409, [
            'success' => false,
            'error' => [
                'code' => 'EVENT_FULL',
                'message' => 'Event is at full capacity',
            ],
        ]);

        // Request should return cached 409
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $idempotencyKey,
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $response->assertStatus(409);
        $response->assertHeader('X-Idempotency-Replayed', 'true');
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'EVENT_FULL',
            ],
        ]);
    }

    /**
     * Test request_id is different on each replay.
     */
    public function test_request_id_is_different_on_each_replay(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);
        $idempotencyKey = 'multi-replay-'.uniqid();

        // Cache a response
        $cacheKey = $this->idempotencyService->getKey($user->id, $event->id, $idempotencyKey);
        $this->idempotencyService->cacheResponse($cacheKey, 201, [
            'success' => true,
            'data' => ['id' => 1],
        ]);

        // First replay
        $response1 = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $idempotencyKey,
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $requestId1 = $response1->headers->get('X-Request-ID');

        // Second replay
        $response2 = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $idempotencyKey,
            ])
            ->postJson("/api/v1/events/{$event->id}/reservations");

        $requestId2 = $response2->headers->get('X-Request-ID');

        // Request IDs should be different
        $this->assertNotEquals($requestId1, $requestId2);

        // Both should be replays
        $response1->assertHeader('X-Idempotency-Replayed', 'true');
        $response2->assertHeader('X-Idempotency-Replayed', 'true');
    }
}
