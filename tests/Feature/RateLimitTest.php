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

    public function test_login_is_limited_per_account_so_a_shared_ip_does_not_lock_out_a_class(): void
    {
        $login = fn (string $email) => $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'wrong-password']);
        for ($i = 0; $i < 10; $i++) {
            $login('guessed@example.com')->assertUnprocessable();
        }
        $login('guessed@example.com')->assertTooManyRequests();

        // Classmates behind the same address can still sign in.
        for ($student = 1; $student <= 30; $student++) {
            $login("student{$student}@example.com")->assertUnprocessable();
        }
    }

    public function test_a_class_behind_one_ip_can_all_see_the_plans(): void
    {
        // Thirty students opening the home page (plans) and sign-up (plans again) in one minute.
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/auth/registration-options')->assertOk();
        }
    }
}
