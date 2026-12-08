<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\OfflineAccessGrant;
use App\Models\OfflinePracticePackage;
use App\Models\Training;
use App\Models\User;
use App\Services\OfflineAccessService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflineFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_offline_route_is_for_signed_in_active_students_only(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/offline/'));

        $this->assertCount(7, $routes);
        foreach ($routes as $route) {
            // The access check also answers inactive accounts: their downloads must be removed.
            $required = $route->uri() === 'api/offline/check' ? [] : ['active'];
            foreach ([...$required, 'auth:sanctum', 'password.changed', 'role:student'] as $middleware) {
                $this->assertContains($middleware, $route->gatherMiddleware(), $route->uri());
                $this->assertNotContains($middleware, $route->excludedMiddleware(), $route->uri());
            }
        }

        $this->postJson('/api/offline/check')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create(['role' => 'parent']));
        $this->postJson('/api/offline/check')->assertForbidden();
    }

    public function test_offline_download_is_on_by_default(): void
    {
        $course = Course::factory()->create();

        $this->assertTrue($course->allow_offline_download);
        $this->assertTrue($course->fresh()->allow_offline_download);
    }

    public function test_course_status_gives_the_reason_downloads_must_go(): void
    {
        $service = app(OfflineAccessService::class);
        $student = User::factory()->create(['role' => 'student']);
        $course = Course::factory()->create(['scope' => 'general', 'price' => 0]);
        $this->assertSame('active', $service->courseStatus($student, $course));

        $course->update(['allow_offline_download' => false]);
        $this->assertSame('offline_disabled', $service->courseStatus($student, $course));

        $course->update(['allow_offline_download' => true, 'archived_at' => now()]);
        $this->assertSame('course_archived', $service->courseStatus($student, $course));

        $course->update(['archived_at' => null, 'price' => 250]);
        $this->assertSame('access_ended', $service->courseStatus($student, $course));

        $student->forceFill(['is_active' => false])->save();
        $this->assertSame('account_inactive', $service->courseStatus($student, $course));
    }

    public function test_content_version_follows_content_and_ignores_reordering(): void
    {
        $lesson = Lesson::factory()->create(['summary' => 'Before']);
        $version = fn () => app(OfflineAccessService::class)->contentVersion($lesson->fresh());
        $original = $version();

        $this->travel(1)->hours();
        $lesson->update(['position' => 9]);
        $this->assertSame($original, $version());

        $lesson->update(['summary' => 'After']);
        $edited = $version();
        $this->assertNotSame($original, $edited);

        $lesson->mediaAssets()->create(['kind' => 'video', 'status' => 'published', 'disk' => 'local', 'path' => 'a.mp4', 'original_name' => 'a.mp4', 'mime_type' => 'video/mp4', 'size_bytes' => 10]);
        $withVideo = $version();
        $this->assertNotSame($edited, $withVideo);

        $lesson->sections()->create(['type' => 'paragraph', 'title' => 'x', 'content' => ['text' => 'x'], 'sort_order' => 1]);
        $this->assertNotSame($withVideo, $version());
    }

    public function test_a_student_has_one_grant_per_course(): void
    {
        $grant = ['user_id' => User::factory()->create()->id, 'course_id' => Course::factory()->create()->id, 'first_granted_at' => now(), 'confirmed_at' => now(), 'expires_at' => now()->addDays(7)];
        OfflineAccessGrant::create($grant);

        $this->expectException(UniqueConstraintViolationException::class);
        OfflineAccessGrant::create($grant);
    }

    public function test_a_practice_package_never_serializes_its_answers(): void
    {
        $lesson = Lesson::factory()->create();
        $training = Training::create(['trainable_type' => $lesson->getMorphClass(), 'trainable_id' => $lesson->id, 'type' => 'practice', 'title_ar' => 'تدريب', 'title_en' => 'Practice', 'status' => 'published', 'passing_score' => 50]);
        $package = OfflinePracticePackage::create(['training_id' => $training->id, 'student_id' => User::factory()->create()->id, 'question_snapshot' => [['correct_option' => 2]]]);

        $this->assertSame(2, $package->fresh()->question_snapshot[0]['correct_option']);
        $this->assertStringNotContainsString('correct_option', $package->fresh()->toJson());
    }
}
