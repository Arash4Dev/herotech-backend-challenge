<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 16.6 & 16.7: TRUE parallel HTTP tests via Guzzle Pool.
 *
 * REQUIRED - Zero Oversell Proof & Anti-Double-Decrement Proof.
 *
 * IMPORTANT: These tests make REAL HTTP requests to nginx.
 * They MUST be run with phpunit-concurrency.xml which uses MySQL.
 *
 * Run with:
 *   make test-concurrency           # N=50 (CI default)
 *   make test-concurrency-full      # N=200 (authoritative proof)
 *
 * Environment Variables:
 *   CONCURRENCY_TEST_USERS=200      # Override N for multi-user test
 *   CONCURRENCY_TEST_URL=http://nginx
 *
 * @see Requirements 2.2, 2.3, 2.4, 5.2, 5.3
 */
#[Group('concurrency-http')]
class ConcurrencyHttpTest extends TestCase
{
    private string $baseUrl;

    private Client $client;

    /** @var array<int> */
    private array $createdUserIds = [];

    /** @var array<int> */
    private array $createdEventIds = [];

    /**
     * Number of concurrent users for multi-user test.
     * Default: 50 (CI), Override with CONCURRENCY_TEST_USERS=200 for authoritative proof.
     */
    private int $concurrentUsers;

    protected function setUp(): void
    {
        parent::setUp();

        // Use environment variable or default to nginx (for docker-compose)
        $this->baseUrl = env('CONCURRENCY_TEST_URL', 'http://nginx');

        // Parameterized N: default 50 for CI, 200 for authoritative proof
        $this->concurrentUsers = (int) env('CONCURRENCY_TEST_USERS', 50);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'timeout' => 120, // Increased for N=200
            'http_errors' => false,
        ]);

        $this->createdUserIds = [];
        $this->createdEventIds = [];
    }

    protected function tearDown(): void
    {
        // Clean up created data
        if (! empty($this->createdEventIds)) {
            // Reservations will be deleted by CASCADE
            Event::whereIn('id', $this->createdEventIds)->delete();
        }

        if (! empty($this->createdUserIds)) {
            // Delete tokens first
            DB::table('personal_access_tokens')
                ->whereIn('tokenable_id', $this->createdUserIds)
                ->delete();
            User::whereIn('id', $this->createdUserIds)->delete();
        }

        parent::tearDown();
    }

    /**
     * Test N parallel requests from different users (parameterized).
     *
     * Scenario:
     * - Event with capacity 10
     * - N different users send concurrent requests (N=50 CI, N=200 authoritative)
     * - Expected: exactly 10 succeed (201), exactly (N-10) get EVENT_FULL (409)
     * - ZERO RESERVATION_EXISTS (each user is unique - if >0, indicates bug!)
     *
     * Environment: CONCURRENCY_TEST_USERS=50|200
     *
     * @group concurrency-http
     */
    public function test_n_parallel_requests_exactly_capacity_succeed(): void
    {
        $capacity = 10;
        $n = $this->concurrentUsers;

        fwrite(STDERR, "\n[ConcurrencyHttpTest] Running with N={$n} users, capacity={$capacity}\n");

        // Create event with capacity 10
        $event = Event::factory()->create([
            'capacity' => $capacity,
            'reserved_count' => 0,
        ]);
        $this->createdEventIds[] = $event->id;

        // Create N users with tokens
        $users = [];
        for ($i = 0; $i < $n; $i++) {
            $user = User::factory()->create();
            $this->createdUserIds[] = $user->id;
            $token = $user->createToken('test-token')->plainTextToken;
            $users[] = ['user' => $user, 'token' => $token];
        }

        // Build requests
        $requests = function () use ($users, $event) {
            foreach ($users as $userData) {
                yield new Request(
                    'POST',
                    "/api/v1/events/{$event->id}/reservations",
                    [
                        'Authorization' => 'Bearer '.$userData['token'],
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ]
                );
            }
        };

        // Execute with Guzzle Pool (TRUE parallel)
        $results = [
            'success' => 0,
            'event_full' => 0,
            'reservation_exists' => 0,
            'other' => 0,
            'errors' => [],
        ];

        $pool = new Pool($this->client, $requests(), [
            'concurrency' => min($n, 100), // Cap concurrency to avoid overwhelming server
            'fulfilled' => function ($response) use (&$results) {
                $status = $response->getStatusCode();
                $body = json_decode($response->getBody()->getContents(), true);

                if ($status === 201) {
                    $results['success']++;
                } elseif ($status === 409) {
                    $code = $body['error']['code'] ?? '';
                    if ($code === 'EVENT_FULL') {
                        $results['event_full']++;
                    } elseif ($code === 'RESERVATION_EXISTS') {
                        $results['reservation_exists']++;
                    } else {
                        $results['other']++;
                        $results['errors'][] = "409 with code: $code";
                    }
                } else {
                    $results['other']++;
                    $results['errors'][] = "Status $status: ".json_encode($body);
                }
            },
            'rejected' => function ($reason) use (&$results) {
                $results['other']++;
                $results['errors'][] = 'Rejected: '.$reason->getMessage();
            },
        ]);

        $promise = $pool->promise();
        $promise->wait();

        // Debug output
        fwrite(STDERR, "\n[Results] success={$results['success']}, event_full={$results['event_full']}, ".
            "reservation_exists={$results['reservation_exists']}, other={$results['other']}\n");

        if ($results['other'] > 0) {
            fwrite(STDERR, 'Errors: '.implode("\n", $results['errors'])."\n");
        }

        // Assertions
        $this->assertEquals($capacity, $results['success'],
            "Exactly {$capacity} requests should succeed (201)");
        $this->assertEquals($n - $capacity, $results['event_full'],
            'Exactly '.($n - $capacity).' requests should get EVENT_FULL (409)');

        // CRITICAL: RESERVATION_EXISTS must be 0 - if >0, indicates duplicate user bug!
        $this->assertEquals(0, $results['reservation_exists'],
            'BUG DETECTED: RESERVATION_EXISTS > 0 means duplicate user requests leaked through. '.
            'Each user is unique, so this should NEVER happen. Check user creation or token handling.');

        $this->assertEquals(0, $results['other'], 'No other errors');

        // Verify database state
        $event->refresh();
        $this->assertEquals($capacity, $event->reserved_count,
            "reserved_count should be exactly {$capacity}");

        $confirmedCount = Reservation::where('event_id', $event->id)
            ->where('status', ReservationStatus::CONFIRMED)
            ->count();
        $this->assertEquals($capacity, $confirmedCount,
            "Exactly {$capacity} CONFIRMED reservations");

        // Run consistency check
        $exitCode = Artisan::call('reservations:verify-consistency');
        $this->assertEquals(0, $exitCode, 'Consistency check should pass');

        fwrite(STDERR, "[ConcurrencyHttpTest] PASSED: Zero Oversell verified with N={$n}\n");
    }

    /**
     * Test same user sending 2 parallel requests.
     *
     * Scenario:
     * - Event with capacity 10
     * - Same user sends 2 concurrent requests
     * - Expected: 1 success (201), 1 RESERVATION_EXISTS (409)
     * - reserved_count should be exactly 1
     *
     * @group concurrency-http
     */
    public function test_same_user_double_fire(): void
    {
        // Create event with capacity 10
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
        ]);
        $this->createdEventIds[] = $event->id;

        // Create single user with token
        $user = User::factory()->create();
        $this->createdUserIds[] = $user->id;
        $token = $user->createToken('test-token')->plainTextToken;

        // Build 2 identical requests
        $requests = function () use ($token, $event) {
            for ($i = 0; $i < 2; $i++) {
                yield new Request(
                    'POST',
                    "/api/v1/events/{$event->id}/reservations",
                    [
                        'Authorization' => 'Bearer '.$token,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ]
                );
            }
        };

        // Execute with Guzzle Pool
        $results = [
            'success' => 0,
            'reservation_exists' => 0,
            'other' => 0,
            'errors' => [],
        ];

        $pool = new Pool($this->client, $requests(), [
            'concurrency' => 2,
            'fulfilled' => function ($response) use (&$results) {
                $status = $response->getStatusCode();
                $body = json_decode($response->getBody()->getContents(), true);

                if ($status === 201) {
                    $results['success']++;
                } elseif ($status === 409) {
                    $code = $body['error']['code'] ?? '';
                    if ($code === 'RESERVATION_EXISTS') {
                        $results['reservation_exists']++;
                    } else {
                        $results['other']++;
                        $results['errors'][] = "409 with code: $code";
                    }
                } else {
                    $results['other']++;
                    $results['errors'][] = "Status $status: ".json_encode($body);
                }
            },
            'rejected' => function ($reason) use (&$results) {
                $results['other']++;
                $results['errors'][] = 'Rejected: '.$reason->getMessage();
            },
        ]);

        $promise = $pool->promise();
        $promise->wait();

        // Debug output if test fails
        if ($results['other'] > 0) {
            fwrite(STDERR, "\nErrors: ".implode("\n", $results['errors'])."\n");
        }

        // Assertions
        $this->assertEquals(1, $results['success'], 'Exactly 1 request should succeed (201)');
        $this->assertEquals(1, $results['reservation_exists'], 'Exactly 1 request should get RESERVATION_EXISTS (409)');
        $this->assertEquals(0, $results['other'], 'No other errors');

        // Verify database state
        $event->refresh();
        $this->assertEquals(1, $event->reserved_count, 'reserved_count should be exactly 1');

        $reservationCount = Reservation::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->count();
        $this->assertEquals(1, $reservationCount, 'Exactly 1 reservation for this user');
    }

    /**
     * Test consistency invariant after concurrent operations.
     *
     * Property 2: Consistency Invariant
     * For all events: reserved_count == COUNT(CONFIRMED reservations)
     *
     * @group concurrency-http
     */
    public function test_consistency_invariant_after_concurrent_operations(): void
    {
        // Create event with capacity 20
        $event = Event::factory()->create([
            'capacity' => 20,
            'reserved_count' => 0,
        ]);
        $this->createdEventIds[] = $event->id;

        // Create 30 users
        $users = [];
        for ($i = 0; $i < 30; $i++) {
            $user = User::factory()->create();
            $this->createdUserIds[] = $user->id;
            $token = $user->createToken('test-token')->plainTextToken;
            $users[] = ['user' => $user, 'token' => $token];
        }

        // Build requests
        $requests = function () use ($users, $event) {
            foreach ($users as $userData) {
                yield new Request(
                    'POST',
                    "/api/v1/events/{$event->id}/reservations",
                    [
                        'Authorization' => 'Bearer '.$userData['token'],
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ]
                );
            }
        };

        // Execute
        $pool = new Pool($this->client, $requests(), [
            'concurrency' => 30,
            'fulfilled' => function ($response) {
                // Just execute, we'll check consistency after
            },
            'rejected' => function ($reason) {
                // Ignore rejections for this test
            },
        ]);

        $promise = $pool->promise();
        $promise->wait();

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
     * Test double cancel - concurrent requests.
     *
     * Scenario:
     * - Create a CONFIRMED reservation
     * - Send 2 concurrent cancel requests
     * - Expected: 1 success (200), 1 ALREADY_CANCELED (409)
     * - reserved_count decremented exactly once (no underflow)
     *
     * @group concurrency-http
     */
    public function test_double_cancel_concurrent(): void
    {
        // Create event with 1 reservation
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 1,
        ]);
        $this->createdEventIds[] = $event->id;

        // Create user and reservation
        $user = User::factory()->create();
        $this->createdUserIds[] = $user->id;
        $token = $user->createToken('test-token')->plainTextToken;

        $reservation = Reservation::factory()->create([
            'event_id' => $event->id,
            'user_id' => $user->id,
            'status' => ReservationStatus::CONFIRMED,
        ]);

        // Build 2 identical cancel requests
        $requests = function () use ($token, $reservation) {
            for ($i = 0; $i < 2; $i++) {
                yield new Request(
                    'POST',
                    "/api/v1/reservations/{$reservation->id}/cancel",
                    [
                        'Authorization' => 'Bearer '.$token,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ]
                );
            }
        };

        // Execute with Guzzle Pool
        $results = [
            'success' => 0,
            'already_canceled' => 0,
            'other' => 0,
            'errors' => [],
        ];

        $pool = new Pool($this->client, $requests(), [
            'concurrency' => 2,
            'fulfilled' => function ($response) use (&$results) {
                $status = $response->getStatusCode();
                $body = json_decode($response->getBody()->getContents(), true);

                if ($status === 200) {
                    $results['success']++;
                } elseif ($status === 409) {
                    $code = $body['error']['code'] ?? '';
                    if ($code === 'ALREADY_CANCELED') {
                        $results['already_canceled']++;
                    } else {
                        $results['other']++;
                        $results['errors'][] = "409 with code: $code";
                    }
                } else {
                    $results['other']++;
                    $results['errors'][] = "Status $status: ".json_encode($body);
                }
            },
            'rejected' => function ($reason) use (&$results) {
                $results['other']++;
                $results['errors'][] = 'Rejected: '.$reason->getMessage();
            },
        ]);

        $promise = $pool->promise();
        $promise->wait();

        // Debug output if test fails
        if ($results['other'] > 0) {
            fwrite(STDERR, "\nErrors: ".implode("\n", $results['errors'])."\n");
        }

        // Assertions
        $this->assertEquals(1, $results['success'], 'Exactly 1 cancel should succeed (200)');
        $this->assertEquals(1, $results['already_canceled'], 'Exactly 1 should get ALREADY_CANCELED (409)');
        $this->assertEquals(0, $results['other'], 'No other errors');

        // Verify database state - reserved_count should be 0 (decremented exactly once)
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count, 'reserved_count should be 0 (decremented exactly once)');

        // Verify reservation is CANCELED
        $reservation->refresh();
        $this->assertEquals(ReservationStatus::CANCELED, $reservation->status);
        $this->assertNotNull($reservation->canceled_at);
    }

    /**
     * Test multiple concurrent cancels (stress test).
     *
     * Scenario:
     * - Create a CONFIRMED reservation
     * - Send 10 concurrent cancel requests
     * - Expected: exactly 1 success, 9 ALREADY_CANCELED
     * - reserved_count decremented exactly once
     *
     * @group concurrency-http
     */
    public function test_multiple_concurrent_cancels(): void
    {
        // Create event with 1 reservation
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 1,
        ]);
        $this->createdEventIds[] = $event->id;

        // Create user and reservation
        $user = User::factory()->create();
        $this->createdUserIds[] = $user->id;
        $token = $user->createToken('test-token')->plainTextToken;

        $reservation = Reservation::factory()->create([
            'event_id' => $event->id,
            'user_id' => $user->id,
            'status' => ReservationStatus::CONFIRMED,
        ]);

        // Build 10 identical cancel requests
        $requests = function () use ($token, $reservation) {
            for ($i = 0; $i < 10; $i++) {
                yield new Request(
                    'POST',
                    "/api/v1/reservations/{$reservation->id}/cancel",
                    [
                        'Authorization' => 'Bearer '.$token,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ]
                );
            }
        };

        // Execute with Guzzle Pool
        $results = [
            'success' => 0,
            'already_canceled' => 0,
            'other' => 0,
            'errors' => [],
        ];

        $pool = new Pool($this->client, $requests(), [
            'concurrency' => 10,
            'fulfilled' => function ($response) use (&$results) {
                $status = $response->getStatusCode();
                $body = json_decode($response->getBody()->getContents(), true);

                if ($status === 200) {
                    $results['success']++;
                } elseif ($status === 409) {
                    $code = $body['error']['code'] ?? '';
                    if ($code === 'ALREADY_CANCELED') {
                        $results['already_canceled']++;
                    } else {
                        $results['other']++;
                        $results['errors'][] = "409 with code: $code";
                    }
                } else {
                    $results['other']++;
                    $results['errors'][] = "Status $status: ".json_encode($body);
                }
            },
            'rejected' => function ($reason) use (&$results) {
                $results['other']++;
                $results['errors'][] = 'Rejected: '.$reason->getMessage();
            },
        ]);

        $promise = $pool->promise();
        $promise->wait();

        // Debug output if test fails
        if ($results['other'] > 0) {
            fwrite(STDERR, "\nErrors: ".implode("\n", $results['errors'])."\n");
        }

        // Assertions
        $this->assertEquals(1, $results['success'], 'Exactly 1 cancel should succeed');
        $this->assertEquals(9, $results['already_canceled'], 'Exactly 9 should get ALREADY_CANCELED');
        $this->assertEquals(0, $results['other'], 'No other errors');

        // Verify database state
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count, 'reserved_count should be 0');
    }

    /**
     * Test idempotency with concurrent requests.
     *
     * Scenario:
     * - Event with capacity 10
     * - Same user sends 2 concurrent requests with SAME Idempotency-Key
     * - Expected: 1 success (201), 1 replay with X-Idempotency-Replayed=true
     * - reserved_count should be exactly 1 (not 2!)
     *
     * This tests that idempotency prevents double-reservation even under concurrency.
     *
     * @group concurrency-http
     */
    public function test_idempotency_with_concurrent_requests(): void
    {
        // Create event with capacity 10
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
        ]);
        $this->createdEventIds[] = $event->id;

        // Create single user with token
        $user = User::factory()->create();
        $this->createdUserIds[] = $user->id;
        $token = $user->createToken('test-token')->plainTextToken;

        // Same idempotency key for both requests
        $idempotencyKey = 'test-idem-'.Str::uuid()->toString();

        // Build 2 requests with SAME Idempotency-Key
        $requests = function () use ($token, $event, $idempotencyKey) {
            for ($i = 0; $i < 2; $i++) {
                yield new Request(
                    'POST',
                    "/api/v1/events/{$event->id}/reservations",
                    [
                        'Authorization' => 'Bearer '.$token,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                        'Idempotency-Key' => $idempotencyKey,
                    ]
                );
            }
        };

        // Execute with Guzzle Pool
        $results = [
            'success_201' => 0,
            'replayed' => 0,
            'reservation_exists' => 0,
            'other' => 0,
            'errors' => [],
        ];

        $pool = new Pool($this->client, $requests(), [
            'concurrency' => 2,
            'fulfilled' => function ($response) use (&$results) {
                $status = $response->getStatusCode();
                $body = json_decode($response->getBody()->getContents(), true);
                $isReplayed = $response->getHeader('X-Idempotency-Replayed')[0] ?? null;

                if ($status === 201) {
                    if ($isReplayed === 'true') {
                        $results['replayed']++;
                    } else {
                        $results['success_201']++;
                    }
                } elseif ($status === 409) {
                    $code = $body['error']['code'] ?? '';
                    if ($code === 'RESERVATION_EXISTS') {
                        $results['reservation_exists']++;
                    } else {
                        $results['other']++;
                        $results['errors'][] = "409 with code: $code";
                    }
                } else {
                    $results['other']++;
                    $results['errors'][] = "Status $status: ".json_encode($body);
                }
            },
            'rejected' => function ($reason) use (&$results) {
                $results['other']++;
                $results['errors'][] = 'Rejected: '.$reason->getMessage();
            },
        ]);

        $promise = $pool->promise();
        $promise->wait();

        // Debug output
        fwrite(STDERR, "\n[IdempotencyTest] success_201={$results['success_201']}, replayed={$results['replayed']}, ".
            "reservation_exists={$results['reservation_exists']}, other={$results['other']}\n");

        if ($results['other'] > 0 || $results['reservation_exists'] > 0) {
            fwrite(STDERR, 'Errors: '.implode("\n", $results['errors'])."\n");
        }

        // Assertions - Two valid outcomes under concurrency:
        // Outcome A: 1 success + 1 replayed (idempotency worked perfectly)
        // Outcome B: 1 success + 1 RESERVATION_EXISTS (race before idempotency cached)
        // Both are acceptable, but reserved_count MUST be exactly 1

        $totalSuccess = $results['success_201'] + $results['replayed'];
        $this->assertGreaterThanOrEqual(1, $results['success_201'],
            'At least 1 request should succeed with 201 (not replayed)');
        $this->assertEquals(2, $totalSuccess + $results['reservation_exists'],
            'Total of success + replayed + reservation_exists should be 2');
        $this->assertEquals(0, $results['other'], 'No other errors');

        // CRITICAL: reserved_count must be exactly 1 regardless of outcome
        $event->refresh();
        $this->assertEquals(1, $event->reserved_count,
            'reserved_count should be exactly 1 (idempotency must prevent double-reservation)');

        $reservationCount = Reservation::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->where('status', ReservationStatus::CONFIRMED)
            ->count();
        $this->assertEquals(1, $reservationCount,
            'Exactly 1 CONFIRMED reservation for this user');

        fwrite(STDERR, "[IdempotencyTest] PASSED: Idempotency under concurrency verified\n");
    }
}
