<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_route_keeps_its_own_limit(): void
    {
        // The registration page loads options and checks fields: that must not use up the login limit.
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/api/auth/registration-options')->assertOk();
        }
        $login = fn () => $this->postJson('/api/auth/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password']);
        for ($i = 0; $i < 10; $i++) {
            $login()->assertUnprocessable();
        }

        // Login's own limit (10 per minute) still applies.
        $login()->assertTooManyRequests();
    }
}
