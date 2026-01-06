<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_health_endpoint_returns_success(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => ['status' => 'healthy'],
            ])
            ->assertJsonStructure([
                'success',
                'data' => ['status'],
                'request_id',
            ]);
    }
}
