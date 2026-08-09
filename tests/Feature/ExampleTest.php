<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic test example. "/" now serves the auth-only Dashboard (see
     * routes/web.php), so this asserts the public results page — the
     * original home page, moved to its own dedicated path but keeping the
     * same route name — still returns a successful response for a guest.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertStatus(200);
    }
}
