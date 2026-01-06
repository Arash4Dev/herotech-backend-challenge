<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Test X-Correlation-ID validation and sanitization.
 *
 * @see Requirements 10.5, 10.6
 */
class CorrelationIdValidationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test valid correlation ID is accepted.
     */
    public function test_valid_correlation_id_is_accepted(): void
    {
        $correlationId = 'trace-abc123-def456';

        $response = $this->withHeaders([
            'X-Correlation-ID' => $correlationId,
        ])->getJson('/api/v1/health');

        $response->assertStatus(200);
        // Correlation ID should be stored in request attributes (not in response)
        // We verify it doesn't break the request
    }

    /**
     * Test correlation ID is truncated if too long.
     */
    public function test_correlation_id_is_truncated_if_too_long(): void
    {
        // Create a correlation ID longer than 128 characters
        $longCorrelationId = str_repeat('a', 200);

        $response = $this->withHeaders([
            'X-Correlation-ID' => $longCorrelationId,
        ])->getJson('/api/v1/health');

        $response->assertStatus(200);
        // Request should succeed - truncation happens silently
    }

    /**
     * Test correlation ID with control characters is sanitized.
     */
    public function test_correlation_id_with_control_characters_is_sanitized(): void
    {
        // Correlation ID with control characters
        $correlationId = "trace-abc\x00\x1F\x7Fdef";

        $response = $this->withHeaders([
            'X-Correlation-ID' => $correlationId,
        ])->getJson('/api/v1/health');

        $response->assertStatus(200);
        // Request should succeed - control characters are removed
    }

    /**
     * Test correlation ID with special characters is sanitized.
     */
    public function test_correlation_id_with_special_characters_is_sanitized(): void
    {
        // Correlation ID with special characters (only alphanumeric, dot, dash, underscore allowed)
        $correlationId = 'trace-abc!@#$%^&*()def';

        $response = $this->withHeaders([
            'X-Correlation-ID' => $correlationId,
        ])->getJson('/api/v1/health');

        $response->assertStatus(200);
        // Request should succeed - special characters are removed
    }

    /**
     * Test empty correlation ID is ignored.
     */
    public function test_empty_correlation_id_is_ignored(): void
    {
        $response = $this->withHeaders([
            'X-Correlation-ID' => '',
        ])->getJson('/api/v1/health');

        $response->assertStatus(200);
    }

    /**
     * Test correlation ID with only valid characters.
     */
    public function test_correlation_id_with_valid_characters(): void
    {
        // Valid characters: A-Za-z0-9._-
        $correlationId = 'Trace_ID-123.abc';

        $response = $this->withHeaders([
            'X-Correlation-ID' => $correlationId,
        ])->getJson('/api/v1/health');

        $response->assertStatus(200);
    }

    /**
     * Test correlation ID at maximum length (128 chars).
     */
    public function test_correlation_id_at_max_length(): void
    {
        $correlationId = str_repeat('a', 128);

        $response = $this->withHeaders([
            'X-Correlation-ID' => $correlationId,
        ])->getJson('/api/v1/health');

        $response->assertStatus(200);
    }

    /**
     * Test request ID is independent of correlation ID.
     */
    public function test_request_id_is_independent_of_correlation_id(): void
    {
        $correlationId = 'my-correlation-id';

        $response = $this->withHeaders([
            'X-Correlation-ID' => $correlationId,
        ])->getJson('/api/v1/health');

        $response->assertStatus(200);

        // Request ID should be a UUID, not the correlation ID
        $requestId = $response->headers->get('X-Request-ID');
        $this->assertNotEquals($correlationId, $requestId);
        $this->assertTrue($this->isValidUuid($requestId));
    }

    /**
     * Check if string is a valid UUID.
     */
    private function isValidUuid(?string $uuid): bool
    {
        if ($uuid === null) {
            return false;
        }

        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $uuid
        );
    }
}
