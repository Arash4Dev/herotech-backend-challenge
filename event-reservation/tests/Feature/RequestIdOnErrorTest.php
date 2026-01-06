<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Test that X-Request-ID is present on all error responses.
 *
 * @see Requirements 7.8, 10.5, 10.6
 */
class RequestIdOnErrorTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test X-Request-ID is present on 404 Not Found.
     */
    public function test_request_id_on_404_error(): void
    {
        $response = $this->getJson('/api/v1/events/99999');

        $response->assertStatus(404);
        $response->assertHeader('X-Request-ID');

        $requestId = $response->headers->get('X-Request-ID');
        $this->assertNotEmpty($requestId);
        $this->assertTrue($this->isValidUuid($requestId));

        // Verify request_id in body matches header
        $response->assertJsonStructure(['request_id']);
        $this->assertEquals($requestId, $response->json('request_id'));
    }

    /**
     * Test X-Request-ID is present on 500 Internal Error.
     */
    public function test_request_id_on_500_error(): void
    {
        // Create a route that throws an exception
        \Illuminate\Support\Facades\Route::get('/api/v1/test-500', function () {
            throw new \Exception('Test internal error');
        });

        $response = $this->getJson('/api/v1/test-500');

        $response->assertStatus(500);
        $response->assertHeader('X-Request-ID');

        $requestId = $response->headers->get('X-Request-ID');
        $this->assertNotEmpty($requestId);
        $this->assertTrue($this->isValidUuid($requestId));

        // Verify request_id in body matches header
        $response->assertJsonStructure(['request_id']);
        $this->assertEquals($requestId, $response->json('request_id'));
    }

    /**
     * Test X-Request-ID is unique per request.
     */
    public function test_request_id_is_unique_per_request(): void
    {
        $response1 = $this->getJson('/api/v1/health');
        $response2 = $this->getJson('/api/v1/health');

        $requestId1 = $response1->headers->get('X-Request-ID');
        $requestId2 = $response2->headers->get('X-Request-ID');

        $this->assertNotEquals($requestId1, $requestId2);
    }

    /**
     * Test X-Request-ID is server-generated (client cannot override).
     */
    public function test_request_id_cannot_be_overridden_by_client(): void
    {
        $clientRequestId = 'client-provided-id-12345';

        $response = $this->withHeaders([
            'X-Request-ID' => $clientRequestId,
        ])->getJson('/api/v1/health');

        $response->assertStatus(200);

        $serverRequestId = $response->headers->get('X-Request-ID');

        // Server should generate its own UUID, not use client's
        $this->assertNotEquals($clientRequestId, $serverRequestId);
        $this->assertTrue($this->isValidUuid($serverRequestId));
    }

    /**
     * Test X-Request-ID is present on success responses.
     */
    public function test_request_id_on_success_response(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertStatus(200);
        $response->assertHeader('X-Request-ID');

        $requestId = $response->headers->get('X-Request-ID');
        $this->assertNotEmpty($requestId);
        $this->assertTrue($this->isValidUuid($requestId));

        // Verify request_id in body matches header
        $response->assertJsonStructure(['request_id']);
        $this->assertEquals($requestId, $response->json('request_id'));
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
