<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminCourseOfflineSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_turning_offline_off_is_audited_and_removes_downloads_at_the_next_check(): void
    {
        $course = Course::factory()->create(['scope' => 'general', 'price' => 0, 'grade' => null, 'semester' => null]);
        $lesson = Lesson::factory()->for($course)->create(['status' => 'published']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get('/admin/courses/'.$course->id.'/edit')->assertOk()
            ->assertSeeInOrder(['type="checkbox" name="allow_offline_download" value="1"', 'checked'], false);

        $this->put('/admin/courses/'.$course->id, ['title' => $course->title, 'allow_offline_download' => '0'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertFalse($course->fresh()->allow_offline_download);
        $log = AuditLog::where('action', 'course.updated')->sole();
        $this->assertTrue((bool) $log->before['allow_offline_download']);
        $this->assertFalse((bool) $log->after['allow_offline_download']);

        Sanctum::actingAs(User::factory()->create(['role' => 'student']));
        $this->postJson('/api/offline/check', ['lessons' => [['courseId' => $course->id, 'lessonId' => $lesson->slug, 'contentVersion' => 'v']]])
            ->assertOk()->assertJsonPath('data.courses.0.reason', 'offline_disabled');
    }

    public function test_an_update_without_the_setting_leaves_it_alone(): void
    {
        $course = Course::factory()->create(['scope' => 'general', 'price' => 0, 'grade' => null, 'semester' => null, 'allow_offline_download' => false]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->put('/admin/courses/'.$course->id, ['title' => 'x'])->assertSessionHasNoErrors();

        $this->assertFalse($course->fresh()->allow_offline_download);
    }
}
