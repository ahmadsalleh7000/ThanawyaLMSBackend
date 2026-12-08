<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The phone replays offline study through the same routes, so the same rule decides. */
class OfflineCompletionRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_video_rule_decides_an_offline_completion(): void
    {
        $course = Course::factory()->create(['scope' => 'general', 'price' => 0]);
        $lesson = Lesson::factory()->for($course)->create(['status' => 'published', 'completion_rules' => ['minimum_video_seconds' => 100, 'require_content_opened' => true]]);
        $student = User::factory()->create(['role' => 'student']);
        Sanctum::actingAs($student);
        $url = "/api/courses/{$course->id}/lessons/{$lesson->slug}";

        $this->patchJson("$url/workspace", ['content_opened' => true, 'playback_seconds' => 99])->assertOk();
        $this->withHeader('Accept-Language', 'ar')->postJson("$url/complete")->assertUnprocessable()
            ->assertJsonPath('message', 'أكمل متطلب مشاهدة الفيديو أولاً.');
        $this->assertSame(0, $student->lessonCompletions()->count());

        $this->patchJson("$url/workspace", ['playback_seconds' => 100])->assertOk();
        $this->postJson("$url/complete")->assertOk();
        $this->postJson("$url/complete")->assertOk();
        $this->assertSame(1, $student->lessonCompletions()->count());
    }
}
