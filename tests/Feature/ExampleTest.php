<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_backend_homepage_returns_the_api_status_response(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJson([
                'name' => '药草88号 API',
                'status' => 'ok',
                'api_prefix' => '/api/v1',
            ])
            ->assertDontSee('Laravel');
    }
}
