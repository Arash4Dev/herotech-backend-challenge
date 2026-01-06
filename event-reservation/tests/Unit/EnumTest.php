<?php

namespace Tests\Unit;

use App\Enums\ErrorCode;
use App\Enums\EventStatus;
use App\Enums\HttpStatus;
use App\Enums\ReservationStatus;
use PHPUnit\Framework\TestCase;

class EnumTest extends TestCase
{
    /**
     * Test EventStatus enum values.
     */
    public function test_event_status_values(): void
    {
        $this->assertEquals('PUBLISHED', EventStatus::PUBLISHED->value);
        $this->assertEquals('CANCELED', EventStatus::CANCELED->value);

        $this->assertCount(2, EventStatus::cases());
        $this->assertEquals(['PUBLISHED', 'CANCELED'], EventStatus::values());
    }

    /**
     * Test EventStatus validation.
     */
    public function test_event_status_validation(): void
    {
        $this->assertTrue(EventStatus::isValid('PUBLISHED'));
        $this->assertTrue(EventStatus::isValid('CANCELED'));
        $this->assertFalse(EventStatus::isValid('DRAFT'));
        $this->assertFalse(EventStatus::isValid('invalid'));
        $this->assertFalse(EventStatus::isValid(''));
    }

    /**
     * Test ReservationStatus enum values.
     */
    public function test_reservation_status_values(): void
    {
        $this->assertEquals('CONFIRMED', ReservationStatus::CONFIRMED->value);
        $this->assertEquals('CANCELED', ReservationStatus::CANCELED->value);

        $this->assertCount(2, ReservationStatus::cases());
        $this->assertEquals(['CONFIRMED', 'CANCELED'], ReservationStatus::values());
    }

    /**
     * Test ReservationStatus isActive method.
     */
    public function test_reservation_status_is_active(): void
    {
        $this->assertTrue(ReservationStatus::CONFIRMED->isActive());
        $this->assertFalse(ReservationStatus::CANCELED->isActive());
    }

    /**
     * Test ErrorCode to HTTP status mapping.
     */
    public function test_error_code_http_status_mapping(): void
    {
        $this->assertEquals(404, ErrorCode::EVENT_NOT_FOUND->httpStatus());
        $this->assertEquals(404, ErrorCode::RESERVATION_NOT_FOUND->httpStatus());
        $this->assertEquals(409, ErrorCode::EVENT_FULL->httpStatus());
        $this->assertEquals(409, ErrorCode::RESERVATION_EXISTS->httpStatus());
        $this->assertEquals(409, ErrorCode::ALREADY_CANCELED->httpStatus());
        $this->assertEquals(403, ErrorCode::FORBIDDEN->httpStatus());
        $this->assertEquals(422, ErrorCode::VALIDATION_ERROR->httpStatus());
        $this->assertEquals(401, ErrorCode::UNAUTHORIZED->httpStatus());
        $this->assertEquals(429, ErrorCode::RATE_LIMITED->httpStatus());
        $this->assertEquals(503, ErrorCode::SERVICE_UNHEALTHY->httpStatus());
        $this->assertEquals(500, ErrorCode::INTERNAL_ERROR->httpStatus());
    }

    /**
     * Test ErrorCode cacheability for idempotency.
     */
    public function test_error_code_cacheability(): void
    {
        // Terminal errors should be cached
        $this->assertTrue(ErrorCode::EVENT_FULL->isCacheable());
        $this->assertTrue(ErrorCode::RESERVATION_EXISTS->isCacheable());
        $this->assertTrue(ErrorCode::VALIDATION_ERROR->isCacheable());

        // Transient errors should NOT be cached
        $this->assertFalse(ErrorCode::RATE_LIMITED->isCacheable());
        $this->assertFalse(ErrorCode::SERVICE_UNHEALTHY->isCacheable());
        $this->assertFalse(ErrorCode::INTERNAL_ERROR->isCacheable());
    }

    /**
     * Test HttpStatus idempotency caching rules.
     */
    public function test_http_status_idempotency_caching(): void
    {
        // Per Requirement 3.4: Cache 201, 409, 422
        $this->assertTrue(HttpStatus::CREATED->shouldCacheForIdempotency());
        $this->assertTrue(HttpStatus::CONFLICT->shouldCacheForIdempotency());
        $this->assertTrue(HttpStatus::UNPROCESSABLE_ENTITY->shouldCacheForIdempotency());

        // Don't cache transient errors
        $this->assertFalse(HttpStatus::TOO_MANY_REQUESTS->shouldCacheForIdempotency());
        $this->assertFalse(HttpStatus::INTERNAL_SERVER_ERROR->shouldCacheForIdempotency());
        $this->assertFalse(HttpStatus::SERVICE_UNAVAILABLE->shouldCacheForIdempotency());
    }

    /**
     * Test HttpStatus classification methods.
     */
    public function test_http_status_classification(): void
    {
        $this->assertTrue(HttpStatus::OK->isSuccess());
        $this->assertTrue(HttpStatus::CREATED->isSuccess());

        $this->assertTrue(HttpStatus::BAD_REQUEST->isClientError());
        $this->assertTrue(HttpStatus::NOT_FOUND->isClientError());

        $this->assertTrue(HttpStatus::INTERNAL_SERVER_ERROR->isServerError());
        $this->assertTrue(HttpStatus::SERVICE_UNAVAILABLE->isServerError());
    }

    /**
     * Test enum string conversion (from string to enum).
     */
    public function test_enum_from_string(): void
    {
        $status = EventStatus::from('PUBLISHED');
        $this->assertEquals(EventStatus::PUBLISHED, $status);

        $reservationStatus = ReservationStatus::from('CONFIRMED');
        $this->assertEquals(ReservationStatus::CONFIRMED, $reservationStatus);
    }

    /**
     * Test invalid enum value throws exception.
     */
    public function test_invalid_enum_value_throws_exception(): void
    {
        $this->expectException(\ValueError::class);
        EventStatus::from('INVALID');
    }

    /**
     * Test tryFrom returns null for invalid value.
     */
    public function test_try_from_returns_null_for_invalid(): void
    {
        $this->assertNull(EventStatus::tryFrom('INVALID'));
        $this->assertNull(ReservationStatus::tryFrom('PENDING'));
    }

    /**
     * Test that invalid DB value causes ValueError (fail-fast policy).
     *
     * This ensures that if database contains invalid status value,
     * the system fails immediately with clear error rather than
     * silently accepting bad data.
     */
    public function test_invalid_db_value_throws_value_error(): void
    {
        // EventStatus
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('"INVALID" is not a valid backing value');
        EventStatus::from('INVALID');
    }

    /**
     * Test ReservationStatus invalid value also throws.
     */
    public function test_reservation_status_invalid_throws(): void
    {
        $this->expectException(\ValueError::class);
        ReservationStatus::from('PENDING');
    }

    /**
     * Test that all possible DB values are handled.
     * This ensures enum covers all CHECK constraint values.
     */
    public function test_enum_covers_all_db_check_values(): void
    {
        // Events CHECK: status IN ('PUBLISHED', 'CANCELED')
        $dbEventStatuses = ['PUBLISHED', 'CANCELED'];
        foreach ($dbEventStatuses as $status) {
            $this->assertNotNull(
                EventStatus::tryFrom($status),
                "EventStatus should handle DB value: {$status}"
            );
        }

        // Reservations CHECK: status IN ('CONFIRMED', 'CANCELED')
        $dbReservationStatuses = ['CONFIRMED', 'CANCELED'];
        foreach ($dbReservationStatuses as $status) {
            $this->assertNotNull(
                ReservationStatus::tryFrom($status),
                "ReservationStatus should handle DB value: {$status}"
            );
        }
    }
}
