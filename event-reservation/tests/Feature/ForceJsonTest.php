<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Test ForceJsonResponseMiddleware behavior.
 *
 * @see Requirements 7.3, 7.4
 */
class ForceJsonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Register test routes
        Route::post('/api/v1/test-post', function () {
            $requestId = request()->attributes->get('request_id');

            return response()->json([
                'success' => true,
                'request_id' => $requestId,
            ])->header('X-Request-ID', $requestId);
        })->middleware(['api']);
    }

    /**
     * Test request with Accept: application/json succeeds.
     */
    public function test_request_with_json_accept_header_succeeds(): void
    {
        $response = $this->withHeaders([
            'Accept' => 'application/json',
        ])->get('/api/v1/health');

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/json');
    }

    /**
     * Test request with Accept: wildcard succeeds.
     */
    public function test_request_with_wildcard_accept_header_succeeds(): void
    {
        $response = $this->withHeaders([
            'Accept' => '*/*',
        ])->get('/api/v1/health');

        $response->assertStatus(200);
    }

    /**
     * Test request without Accept header succeeds (defaults to accepting JSON).
     */
    public function test_request_without_accept_header_succeeds(): void
    {
        $response = $this->call('GET', '/api/v1/health', [], [], [], [
            'HTTP_ACCEPT' => '',
        ]);

        $response->assertStatus(200);
    }

    /**
     * Test request with non-JSON Accept header returns 406.
     */
    public function test_request_with_non_json_accept_header_returns_406(): void
    {
        $response = $this->withHeaders([
            'Accept' => 'text/html',
        ])->get('/api/v1/health');

        $response->assertStatus(406);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'BAD_REQUEST',
                'message' => 'Accept header must include application/json',
            ],
        ]);
        $response->assertHeader('X-Request-ID');
    }

    /**
     * Test request with Accept: text/plain returns 406.
     */
    public function test_request_with_text_plain_accept_returns_406(): void
    {
        $response = $this->withHeaders([
            'Accept' => 'text/plain',
        ])->get('/api/v1/health');

        $response->assertStatus(406);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'BAD_REQUEST',
            ],
        ]);
    }

    /**
     * Test POST request with JSON body and correct Content-Type succeeds.
     */
    public function test_post_with_json_content_type_succeeds(): void
    {
        $response = $this->withHeaders([
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->postJson('/api/v1/test-post', ['test' => 'data']);

        $response->assertStatus(200);
    }

    /**
     * Test POST request with body but wrong Content-Type returns 415.
     */
    public function test_post_with_wrong_content_type_returns_415(): void
    {
        $response = $this->call(
            'POST',
            '/api/v1/test-post',
            [],
            [],
            [],
            [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'text/plain',
                'CONTENT_LENGTH' => '17',
            ],
            'some body content'
        );

        $response->assertStatus(415);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'BAD_REQUEST',
                'message' => 'Content-Type must be application/json for requests with body',
            ],
        ]);
        $response->assertHeader('X-Request-ID');
    }

    /**
     * Test POST request with form-urlencoded Content-Type returns 415.
     */
    public function test_post_with_form_urlencoded_returns_415(): void
    {
        $response = $this->call(
            'POST',
            '/api/v1/test-post',
            [],
            [],
            [],
            [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'CONTENT_LENGTH' => '9',
            ],
            'key=value'
        );

        $response->assertStatus(415);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'BAD_REQUEST',
            ],
        ]);
    }

    /**
     * Test POST request without body doesn't require Content-Type.
     */
    public function test_post_without_body_does_not_require_content_type(): void
    {
        $response = $this->withHeaders([
            'Accept' => 'application/json',
        ])->post('/api/v1/test-post');

        $response->assertStatus(200);
    }

    /**
     * Test Accept header with multiple types including JSON succeeds.
     */
    public function test_accept_with_multiple_types_including_json_succeeds(): void
    {
        $response = $this->withHeaders([
            'Accept' => 'text/html, application/json, */*',
        ])->get('/api/v1/health');

        $response->assertStatus(200);
    }

    /**
     * Test error response format is consistent.
     */
    public function test_error_response_format_is_consistent(): void
    {
        $response = $this->withHeaders([
            'Accept' => 'text/xml',
        ])->get('/api/v1/health');

        $response->assertStatus(406);
        $response->assertJsonStructure([
            'success',
            'error' => [
                'code',
                'message',
            ],
            'request_id',
        ]);
    }
}
