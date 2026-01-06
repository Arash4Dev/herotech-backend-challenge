<?php

namespace Tests\Unit;

use App\Enums\ErrorCode;
use PHPUnit\Framework\TestCase;

/**
 * Contract test to ensure ErrorCode enum matches Requirements 7.5.
 *
 * This test acts as a "spec lock" - if someone adds/removes error codes,
 * they must update both the enum AND this test (and requirements).
 */
class ErrorCodeContractTest extends TestCase
{
    /**
     * Error codes required by Requirements 7.5.
     * This is the canonical list from the spec.
     */
    private const REQUIRED_ERROR_CODES = [
        'EVENT_NOT_FOUND',
        'EVENT_FULL',
        'RESERVATION_EXISTS',
        'RESERVATION_NOT_FOUND',
        'ALREADY_CANCELED',
        'FORBIDDEN',
        'VALIDATION_ERROR',
        'UNAUTHORIZED',
        'RATE_LIMITED',
        'SERVICE_UNHEALTHY',
        'INTERNAL_ERROR',
    ];

    /**
     * HTTP status code mapping per Requirements 7.6.
     */
    private const EXPECTED_HTTP_STATUS = [
        'EVENT_NOT_FOUND' => 404,
        'RESERVATION_NOT_FOUND' => 404,
        'EVENT_FULL' => 409,
        'RESERVATION_EXISTS' => 409,
        'ALREADY_CANCELED' => 409,
        'FORBIDDEN' => 403,
        'VALIDATION_ERROR' => 422,
        'UNAUTHORIZED' => 401,
        'RATE_LIMITED' => 429,
        'SERVICE_UNHEALTHY' => 503,
        'INTERNAL_ERROR' => 500,
    ];

    /**
     * Test all required error codes exist in enum.
     */
    public function test_all_required_error_codes_exist(): void
    {
        $enumValues = array_column(ErrorCode::cases(), 'value');

        foreach (self::REQUIRED_ERROR_CODES as $code) {
            $this->assertContains(
                $code,
                $enumValues,
                "Required error code '{$code}' is missing from ErrorCode enum (per Requirements 7.5)"
            );
        }
    }

    /**
     * Test no undocumented error codes exist.
     *
     * If a new error code is added, it must be documented in requirements.
     * BAD_REQUEST is allowed as a general-purpose code.
     */
    public function test_no_undocumented_error_codes(): void
    {
        $enumValues = array_column(ErrorCode::cases(), 'value');

        // BAD_REQUEST is allowed as general-purpose (not in requirements but useful)
        // EVENT_NOT_AVAILABLE is for non-PUBLISHED events (separate from EVENT_FULL)
        $allowedExtras = ['BAD_REQUEST', 'EVENT_NOT_AVAILABLE'];
        $documented = array_merge(self::REQUIRED_ERROR_CODES, $allowedExtras);

        foreach ($enumValues as $code) {
            $this->assertContains(
                $code,
                $documented,
                "Error code '{$code}' exists in enum but is not documented in requirements. ".
                'Either add to requirements or remove from enum.'
            );
        }
    }

    /**
     * Test HTTP status code mapping matches requirements.
     */
    public function test_http_status_mapping_matches_requirements(): void
    {
        foreach (self::EXPECTED_HTTP_STATUS as $code => $expectedStatus) {
            $errorCode = ErrorCode::from($code);

            $this->assertEquals(
                $expectedStatus,
                $errorCode->httpStatus(),
                "Error code '{$code}' should map to HTTP {$expectedStatus} (per Requirements 7.6)"
            );
        }
    }

    /**
     * Test all error codes have a default message.
     */
    public function test_all_error_codes_have_default_message(): void
    {
        foreach (ErrorCode::cases() as $errorCode) {
            $message = $errorCode->defaultMessage();

            $this->assertNotEmpty(
                $message,
                "Error code '{$errorCode->value}' must have a default message"
            );
            $this->assertIsString($message);
        }
    }

    /**
     * Test cacheability is defined for all error codes.
     */
    public function test_all_error_codes_have_cacheability_defined(): void
    {
        foreach (ErrorCode::cases() as $errorCode) {
            // This should not throw - just verify the method works
            $isCacheable = $errorCode->isCacheable();
            $this->assertIsBool($isCacheable);
        }
    }

    /**
     * Test terminal errors are cacheable, transient are not.
     * Per Requirement 3.4.
     */
    public function test_cacheability_follows_requirement_3_4(): void
    {
        // Terminal errors (same result on retry) - SHOULD be cached
        $terminalErrors = [
            ErrorCode::EVENT_FULL,
            ErrorCode::RESERVATION_EXISTS,
            ErrorCode::ALREADY_CANCELED,
            ErrorCode::VALIDATION_ERROR,
            ErrorCode::EVENT_NOT_FOUND,
            ErrorCode::RESERVATION_NOT_FOUND,
            ErrorCode::FORBIDDEN,
        ];

        foreach ($terminalErrors as $error) {
            $this->assertTrue(
                $error->isCacheable(),
                "Terminal error '{$error->value}' should be cacheable"
            );
        }

        // Transient errors (may succeed on retry) - should NOT be cached
        $transientErrors = [
            ErrorCode::RATE_LIMITED,
            ErrorCode::SERVICE_UNHEALTHY,
            ErrorCode::INTERNAL_ERROR,
        ];

        foreach ($transientErrors as $error) {
            $this->assertFalse(
                $error->isCacheable(),
                "Transient error '{$error->value}' should NOT be cacheable"
            );
        }
    }
}
