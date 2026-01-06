<?php

namespace Tests\Feature;

use App\Enums\ErrorCode;
use App\Exceptions\AlreadyCanceledException;
use App\Exceptions\EventFullException;
use App\Exceptions\EventNotFoundException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\ReservationExistsException;
use App\Exceptions\ReservationNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ExceptionHandlerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Register test routes that throw exceptions
        Route::prefix('api/v1/test')->group(function () {
            Route::get('event-full', fn () => throw new EventFullException(1));
            Route::get('reservation-exists', fn () => throw new ReservationExistsException(1, 1));
            Route::get('already-canceled', fn () => throw new AlreadyCanceledException(1));
            Route::get('reservation-not-found', fn () => throw new ReservationNotFoundException(1));
            Route::get('event-not-found', fn () => throw new EventNotFoundException(1));
            Route::get('forbidden', fn () => throw new ForbiddenException);
            Route::get('generic-error', fn () => throw new \RuntimeException('Test error'));
        });
    }

    public function test_event_full_exception_returns_409_with_correct_format(): void
    {
        $response = $this->getJson('/api/v1/test/event-full');

        $response->assertStatus(409)
            ->assertHeader('X-Request-ID')
            ->assertJsonStructure([
                'success',
                'error' => ['code', 'message'],
                'request_id',
            ])
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => ErrorCode::EVENT_FULL->value,
                    'message' => ErrorCode::EVENT_FULL->defaultMessage(),
                ],
            ]);

        // Verify request_id matches header
        $requestId = $response->json('request_id');
        $this->assertEquals($requestId, $response->headers->get('X-Request-ID'));
    }

    public function test_reservation_exists_exception_returns_409(): void
    {
        $response = $this->getJson('/api/v1/test/reservation-exists');

        $response->assertStatus(409)
            ->assertHeader('X-Request-ID')
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => ErrorCode::RESERVATION_EXISTS->value,
                ],
            ]);
    }

    public function test_already_canceled_exception_returns_409(): void
    {
        $response = $this->getJson('/api/v1/test/already-canceled');

        $response->assertStatus(409)
            ->assertHeader('X-Request-ID')
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => ErrorCode::ALREADY_CANCELED->value,
                ],
            ]);
    }

    public function test_reservation_not_found_exception_returns_404(): void
    {
        $response = $this->getJson('/api/v1/test/reservation-not-found');

        $response->assertStatus(404)
            ->assertHeader('X-Request-ID')
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => ErrorCode::RESERVATION_NOT_FOUND->value,
                ],
            ]);
    }

    public function test_event_not_found_exception_returns_404(): void
    {
        $response = $this->getJson('/api/v1/test/event-not-found');

        $response->assertStatus(404)
            ->assertHeader('X-Request-ID')
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => ErrorCode::EVENT_NOT_FOUND->value,
                ],
            ]);
    }

    public function test_forbidden_exception_returns_403(): void
    {
        $response = $this->getJson('/api/v1/test/forbidden');

        $response->assertStatus(403)
            ->assertHeader('X-Request-ID')
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => ErrorCode::FORBIDDEN->value,
                ],
            ]);
    }

    public function test_generic_exception_returns_500(): void
    {
        $response = $this->getJson('/api/v1/test/generic-error');

        $response->assertStatus(500)
            ->assertHeader('X-Request-ID')
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => ErrorCode::INTERNAL_ERROR->value,
                ],
            ]);
    }

    public function test_request_id_is_always_present_in_error_responses(): void
    {
        $endpoints = [
            '/api/v1/test/event-full',
            '/api/v1/test/reservation-exists',
            '/api/v1/test/already-canceled',
            '/api/v1/test/reservation-not-found',
            '/api/v1/test/event-not-found',
            '/api/v1/test/forbidden',
            '/api/v1/test/generic-error',
        ];

        foreach ($endpoints as $endpoint) {
            $response = $this->getJson($endpoint);

            $this->assertNotNull(
                $response->json('request_id'),
                "request_id missing in response body for $endpoint"
            );
            $this->assertNotNull(
                $response->headers->get('X-Request-ID'),
                "X-Request-ID header missing for $endpoint"
            );
        }
    }

    public function test_request_id_in_body_matches_header(): void
    {
        $response = $this->getJson('/api/v1/test/event-full');

        $bodyRequestId = $response->json('request_id');
        $headerRequestId = $response->headers->get('X-Request-ID');

        $this->assertEquals($bodyRequestId, $headerRequestId);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $bodyRequestId,
            'request_id should be a valid UUID'
        );
    }

    public function test_stack_trace_hidden_in_production(): void
    {
        // Set debug to false
        config(['app.debug' => false]);

        $response = $this->getJson('/api/v1/test/generic-error');

        $response->assertStatus(500);
        $this->assertArrayNotHasKey('trace', $response->json('error.details') ?? []);
        $this->assertArrayNotHasKey('exception', $response->json('error.details') ?? []);
    }
}
