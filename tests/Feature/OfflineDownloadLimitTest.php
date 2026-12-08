<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\OfflineDownloadSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflineDownloadLimitTest extends TestCase
{
    use RefreshDatabase;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lesson = Lesson::factory()->for(Course::factory()->create(['scope' => 'general', 'price' => 0]))->create(['status' => 'published']);
        Sanctum::actingAs(User::factory()->create(['role' => 'student']));
        $this->freezeSecond();
    }

    public function test_the_sixth_download_in_thirty_days_is_refused_until_the_first_one_is_old_enough(): void
    {
        $first = now();
        foreach ([4, 3, 2, 1, 0] as $left) {
            $this->start()->assertCreated()->assertJsonPath('data.downloadsLeft', $left);
            $this->travel(1)->days();
        }

        $this->start()->assertTooManyRequests()
            ->assertJsonPath('code', 'download_limit')
            ->assertJsonPath('availableAt', $first->copy()->addDays(30)->toISOString())
            ->assertHeader('Retry-After', 25 * 86400);
        $this->assertSame(5, OfflineDownloadSession::count());

        $this->travelTo($first->copy()->addDays(30));
        $this->start()->assertCreated();
        $this->start()->assertTooManyRequests();
    }

    public function test_the_limit_is_per_student_and_per_lesson(): void
    {
        $this->startTimes(5);
        $other = Lesson::factory()->for($this->lesson->course)->create(['status' => 'published', 'position' => 99]);
        $this->postJson("/api/offline/lessons/{$other->id}/downloads", ['reason' => 'new'])->assertCreated();

        Sanctum::actingAs(User::factory()->create(['role' => 'student']));
        $this->start()->assertCreated();
    }

    public function test_resuming_does_not_count(): void
    {
        $id = $this->start()->json('data.sessionId');
        foreach (range(1, 6) as $ignored) {
            $this->postJson("/api/offline/downloads/$id/links")->assertOk();
        }
        $this->startTimes(4);
        $this->start()->assertTooManyRequests();
        $this->postJson("/api/offline/downloads/$id/links")->assertOk();
    }

    public function test_a_real_update_is_allowed_at_the_limit_but_a_false_one_is_not(): void
    {
        $this->startTimes(4);
        $id = $this->start()->json('data.sessionId');
        $this->postJson("/api/offline/downloads/$id/complete")->assertOk();

        $this->start('update')->assertTooManyRequests();
        $this->lesson->update(['summary' => 'New']);
        $this->start('update')->assertCreated()->assertJsonPath('data.counted', false)->assertJsonPath('data.downloadsLeft', 0);
        $this->start()->assertTooManyRequests();
    }

    private function startTimes(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->start()->assertCreated();
        }
    }

    private function start(string $reason = 'new')
    {
        return $this->postJson('/api/offline/lessons/'.$this->lesson->id.'/downloads', ['reason' => $reason]);
    }
}
