<?php

namespace Tests\Feature;

use App\Models\AcademicSubject;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\OfflineAccessGrant;
use App\Models\StudentSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\OfflineAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflineAccessCheckTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private Lesson $lesson;

    private string $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->student = User::factory()->create(['role' => 'student']);
        $this->course = Course::factory()->create(['scope' => 'general', 'price' => 100]);
        $this->student->enrollments()->create(['course_id' => $this->course->id, 'status' => 'active', 'enrolled_at' => now()]);
        $this->lesson = Lesson::factory()->for($this->course)->create(['slug' => 'vars', 'status' => 'published']);
        $this->version = app(OfflineAccessService::class)->contentVersion($this->lesson->fresh());
        Sanctum::actingAs($this->student);
        $this->postJson('/api/offline/lessons/'.$this->lesson->id.'/downloads', ['reason' => 'new'])->assertCreated();
    }

    public function test_a_check_renews_access_for_seven_days(): void
    {
        $this->travel(5)->days();
        $this->freezeSecond();

        $this->check()->assertOk()
            ->assertJsonPath('data.courses', [['courseId' => $this->course->id, 'status' => 'active', 'grantExpiresAt' => now()->addDays(7)->toISOString()]])
            ->assertJsonPath('data.lessons', [['courseId' => $this->course->id, 'lessonId' => 'vars', 'status' => 'current']])
            ->assertJsonPath('serverTime', now()->toISOString());
        $this->assertTrue(OfflineAccessGrant::sole()->confirmed_at->equalTo(now()));
    }

    public function test_a_cancelled_or_refunded_enrollment_revokes_once_and_access_can_come_back(): void
    {
        // A refund cancels the enrollment through the same status.
        $this->student->enrollments()->update(['status' => 'cancelled']);
        $this->assertRevoked('access_ended');
        $revokedAt = OfflineAccessGrant::sole()->revoked_at;

        $this->travel(1)->hours();
        $this->assertRevoked('access_ended');
        $this->assertTrue(OfflineAccessGrant::sole()->revoked_at->equalTo($revokedAt));

        $this->student->enrollments()->update(['status' => 'active']);
        $this->check()->assertJsonPath('data.courses.0.status', 'active');
        $this->assertNull(OfflineAccessGrant::sole()->revoked_at);
    }

    public function test_an_ended_subscription_revokes(): void
    {
        $offering = AcademicSubject::where('is_active', true)->firstOrFail();
        $this->student->enrollments()->delete();
        $this->course->update(['scope' => 'academic', 'academic_subject_id' => $offering->id]);
        $subscription = StudentSubscription::create(['student_id' => $this->student->id, 'subscription_plan_id' => SubscriptionPlan::firstOrFail()->id, 'academic_term_id' => $offering->academic_term_id, 'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);
        $this->check()->assertJsonPath('data.courses.0.status', 'active');

        $subscription->update(['ends_at' => now()->subMinute()]);
        $this->assertRevoked('access_ended');
    }

    public function test_an_archived_unpublished_or_offline_disabled_course_revokes(): void
    {
        $this->course->update(['archived_at' => now()]);
        $this->assertRevoked('course_archived');
        $this->course->update(['archived_at' => null, 'is_published' => false]);
        $this->assertRevoked('course_archived');
        $this->course->update(['is_published' => true, 'allow_offline_download' => false]);
        $this->check()->assertJsonPath('data.courses.0.reason', 'offline_disabled');
    }

    public function test_a_deleted_course_is_revoked(): void
    {
        $this->check([['courseId' => 'gone', 'lessonId' => 'x', 'contentVersion' => 'v']])->assertOk()
            ->assertJsonPath('data.courses.0.reason', 'course_archived')->assertJsonPath('data.lessons', []);
    }

    public function test_a_deactivated_account_is_told_to_remove_its_downloads(): void
    {
        $this->student->forceFill(['is_active' => false])->save();
        $this->assertRevoked('account_inactive');
        $this->getJson('/api/offline/courses/'.$this->course->id.'/manifest')->assertForbidden();
    }

    public function test_lessons_are_current_updated_or_removed(): void
    {
        $this->lesson->update(['summary' => 'New text']);
        $new = app(OfflineAccessService::class)->contentVersion($this->lesson->fresh());
        $this->check()->assertJsonPath('data.lessons.0', ['courseId' => $this->course->id, 'lessonId' => 'vars', 'status' => 'updated', 'contentVersion' => $new, 'bytes' => 0]);

        $this->lesson->update(['status' => 'draft']);
        $this->check()->assertJsonPath('data.courses.0.status', 'active')->assertJsonPath('data.lessons.0.status', 'removed');

        $this->lesson->delete();
        $this->check()->assertJsonPath('data.lessons.0.status', 'removed');
    }

    public function test_the_reason_is_in_the_students_language(): void
    {
        $this->student->enrollments()->update(['status' => 'cancelled']);
        $message = $this->withHeader('Accept-Language', 'ar')->check()->json('data.courses.0.message');

        $this->assertSame('انتهى وصولك إلى هذه الدورة، لذلك حُذفت دروسها المنزّلة.', $message);
    }

    public function test_a_malformed_list_is_refused(): void
    {
        $this->check([])->assertUnprocessable();
        $this->check([['courseId' => ['x']]])->assertUnprocessable();
    }

    private function assertRevoked(string $reason): void
    {
        $this->check()->assertOk()->assertJsonPath('data.courses.0.status', 'revoked')->assertJsonPath('data.courses.0.reason', $reason)->assertJsonPath('data.lessons', []);
        $this->assertNotNull(OfflineAccessGrant::sole()->revoked_at);
    }

    private function check(?array $lessons = null)
    {
        return $this->postJson('/api/offline/check', ['lessons' => $lessons ?? [['courseId' => $this->course->id, 'lessonId' => 'vars', 'contentVersion' => $this->version]]]);
    }
}
