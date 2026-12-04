<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\ApiSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SpaCookieAuthTest extends TestCase
{
    use RefreshDatabase;

    private const SPA = ['Origin' => 'http://localhost:3000', 'Referer' => 'http://localhost:3000/login'];

    public function test_spa_login_from_a_stateful_origin_starts_a_session_instead_of_issuing_a_token(): void
    {
        config(['sanctum.stateful' => ['localhost:3000']]);
        $student = User::factory()->create(['role' => 'student', 'password' => 'password']);

        $this->withHeaders(self::SPA)
            ->postJson('/api/auth/login', ['email' => $student->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('token', null)
            ->assertJsonPath('user.id', $student->id);

        $this->assertAuthenticatedAs($student, 'web');
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->withHeaders(self::SPA)->getJson('/api/auth/me')->assertOk()->assertJsonPath('id', $student->id);

        $this->withHeaders(self::SPA)->postJson('/api/auth/logout')->assertOk();
        $this->assertGuest('web');
    }

    public function test_token_clients_are_unchanged_when_spa_cookies_are_enabled(): void
    {
        config(['sanctum.stateful' => ['localhost:3000']]);
        $student = User::factory()->create(['role' => 'student', 'password' => 'password']);

        // No browser origin, e.g. the mobile app: a bearer token as before.
        $token = $this->postJson('/api/auth/login', ['email' => $student->email, 'password' => 'password'])
            ->assertOk()
            ->json('token');

        $this->assertIsString($token);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_spa_cookies_are_off_by_default(): void
    {
        $this->assertSame([], config('sanctum.stateful'));
        $student = User::factory()->create(['role' => 'student', 'password' => 'password']);

        $this->withHeaders(self::SPA)
            ->postJson('/api/auth/login', ['email' => $student->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonMissingPath('token.0')
            ->assertJson(fn ($json) => $json->whereType('token', 'string')->etc());
    }

    public function test_signing_out_everywhere_removes_tokens_and_database_sessions(): void
    {
        config(['session.driver' => 'database']);
        $student = User::factory()->create(['role' => 'student']);
        $other = User::factory()->create(['role' => 'student']);
        $student->createToken('phone');
        foreach ([[$student, 'student-session'], [$other, 'other-session']] as [$user, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        }

        app(ApiSessionService::class)->endAll($student);

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseMissing('sessions', ['id' => 'student-session']);
        $this->assertDatabaseHas('sessions', ['id' => 'other-session']);
    }
}
