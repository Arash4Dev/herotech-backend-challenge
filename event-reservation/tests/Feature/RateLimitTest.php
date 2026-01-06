<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Test rate limiting behavior.
 *
 * @see Requirements 6.1-6.5
 */
class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Clear rate limiters before each test
        RateLimiter::clear('reserve');
        RateLimiter::clear('cancel');
        RateLimiter::clear('read');
        RateLimiter::clear('api');

        // Register test routes with rate limiting
        Route::post('/api/v1/test-reserve', function () {
            $requestId = request()->attributes->get('request_id');

            return response()->json([
                'success' => true,
                'request_id' => $requestId,
            ])->header('X-Request-ID', $requestId);
        })->middleware(['api', 'auth:sanctum', 'throttle:reserve']);

        Route::get('/api/v1/test-read', function () {
            $requestId = request()->attributes->get('request_id');

            return response()->json([
                'success' => true,
                'request_id' => $requestId,
            ])->header('X-Request-ID', $requestId);
        })->middleware(['api', 'auth:sanctum', 'throttle:read']);
    }

    /**
     * Test requests within limit succeed.
     */
    public function test_requests_within_limit_succeed(): void
    {
        $user = User::factory()->create();

        // First request should succeed
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->postJson('/api/v1/test-reserve');

        $response->assertStatus(200);
    }

    /**
     * Test rate limit returns 429 after exceeding limit.
     */
    public function test_rate_limit_returns_429_after_exceeding_limit(): void
    {
        $user = User::factory()->create();

        // Make 10 requests to exhaust the limit
        for ($i = 0; $i < 10; $i++) {
            $response = $this->actingAs($user)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->postJson('/api/v1/test-reserve');

            $response->assertStatus(200, "Request $i should succeed");
        }

        // 11th request should be rate limited
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->postJson('/api/v1/test-reserve');

        $response->assertStatus(429);
    }

    /**
     * Test rate limit response has Retry-After header.
     */
    public function test_rate_limit_has_retry_after_header(): void
    {
        $user = User::factory()->create();

        // Exhaust rate limit
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->postJson('/api/v1/test-reserve');
        }

        // Rate limited request
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->postJson('/api/v1/test-reserve');

        $response->assertStatus(429);
        $response->assertHeader('Retry-After');
    }

    /**
     * Test rate limit error response format.
     */
    public function test_rate_limit_error_response_format(): void
    {
        $user = User::factory()->create();

        // Exhaust rate limit
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->postJson('/api/v1/test-reserve');
        }

        // Rate limited request
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->postJson('/api/v1/test-reserve');

        $response->assertStatus(429);
        $response->assertJsonStructure([
            'success',
            'error' => [
                'code',
                'message',
                'details' => [
                    'retry_after_seconds',
                ],
            ],
            'request_id',
        ]);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'RATE_LIMITED',
            ],
        ]);
    }

    /**
     * Test retry_after_seconds is present in error details.
     */
    public function test_retry_after_seconds_in_error_details(): void
    {
        $user = User::factory()->create();

        // Exhaust rate limit
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->postJson('/api/v1/test-reserve');
        }

        // Rate limited request
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->postJson('/api/v1/test-reserve');

        $response->assertStatus(429);

        $retryAfterSeconds = $response->json('error.details.retry_after_seconds');
        $this->assertIsInt($retryAfterSeconds);
        $this->assertGreaterThan(0, $retryAfterSeconds);
        $this->assertLessThanOrEqual(60, $retryAfterSeconds);
    }

    /**
     * Test X-Request-ID is present on rate limit response.
     */
    public function test_request_id_on_rate_limit_response(): void
    {
        $user = User::factory()->create();

        // Exhaust rate limit
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->postJson('/api/v1/test-reserve');
        }

        // Rate limited request
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->postJson('/api/v1/test-reserve');

        $response->assertStatus(429);
        $response->assertHeader('X-Request-ID');

        $requestId = $response->headers->get('X-Request-ID');
        $this->assertEquals($requestId, $response->json('request_id'));
    }

    /**
     * Test different users have separate rate limits.
     */
    public function test_different_users_have_separate_rate_limits(): void
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        // Exhaust rate limit for user1
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user1)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->postJson('/api/v1/test-reserve');
        }

        // User1 should be rate limited
        $response1 = $this->actingAs($user1)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->postJson('/api/v1/test-reserve');

        $response1->assertStatus(429);

        // User2 should NOT be rate limited
        $response2 = $this->actingAs($user2)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->postJson('/api/v1/test-reserve');

        $response2->assertStatus(200);
    }

    /**
     * Test read rate limiter allows 60 requests per minute.
     */
    public function test_read_limiter_allows_60_per_minute(): void
    {
        $user = User::factory()->create();

        // First 60 requests should succeed
        for ($i = 0; $i < 60; $i++) {
            $response = $this->actingAs($user)
                ->withHeaders([
                    'Accept' => 'application/json',
                ])
                ->getJson('/api/v1/test-read');

            $response->assertStatus(200, "Request $i should succeed");
        }

        // 61st request should be rate limited
        $response = $this->actingAs($user)
            ->withHeaders([
                'Accept' => 'application/json',
            ])
            ->getJson('/api/v1/test-read');

        $response->assertStatus(429);
    }
}
