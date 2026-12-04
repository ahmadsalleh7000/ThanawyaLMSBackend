<?php

namespace Tests\Feature;

use App\Models\AcademicSubject;
use App\Models\AcademicTerm;
use App\Models\Course;
use App\Models\StudentSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\StudentContentAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CourseScopeAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_catalog_contains_general_and_only_subscribed_academic_scope(): void
    {
        $first = $this->term('grade-1', 'semester-1');
        $second = $this->term('grade-2', 'semester-1');
        $student = $this->subscribedStudent($first);
        $allowed = $this->academicCourse($first, 'math-grade-one');
        $denied = $this->academicCourse($second, 'physics-grade-two');
        $general = $this->generalCourse('study-skills');

        Sanctum::actingAs($student);
        $ids = collect($this->getJson('/api/courses')->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($allowed->id));
        $this->assertTrue($ids->contains($general->id));
        $this->assertFalse($ids->contains($denied->id));
        $this->getJson('/api/courses/'.$denied->id)->assertForbidden();
        $this->getJson('/api/courses/'.$general->id)->assertOk();
    }

    public function test_expired_subscription_and_draft_publication_do_not_grant_visibility(): void
    {
        $term = $this->term('grade-1', 'semester-1');
        $student = $this->subscribedStudent($term, now()->subMinute());
        $academic = $this->academicCourse($term, 'expired-academic');
        $draftGeneral = $this->generalCourse('draft-general', false);

        Sanctum::actingAs($student);
        $this->getJson('/api/courses')->assertOk()->assertJsonMissing(['id' => $academic->id])->assertJsonMissing(['id' => $draftGeneral->id]);
        $this->getJson('/api/courses/'.$academic->id)->assertForbidden();
        $this->getJson('/api/courses/'.$draftGeneral->id)->assertNotFound();
    }

    public function test_multiple_active_subscriptions_combine_academic_scopes(): void
    {
        $first = $this->term('grade-1', 'semester-1');
        $second = $this->term('grade-2', 'semester-2');
        $student = $this->subscribedStudent($first);
        $this->subscribe($student, $second);
        $one = $this->academicCourse($first, 'scope-one');
        $two = $this->academicCourse($second, 'scope-two');

        Sanctum::actingAs($student);
        $ids = collect($this->getJson('/api/courses')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($one->id));
        $this->assertTrue($ids->contains($two->id));
    }

    public function test_student_course_payload_preserves_locked_syllabus_without_content(): void
    {
        $term = $this->term('grade-1', 'semester-1');
        $student = $this->subscribedStudent($term);
        $course = $this->academicCourse($term, 'filtered-lessons');
        $course->lessons()->create(['slug' => 'published', 'title' => 'منشور', 'title_en' => 'Published', 'duration_minutes' => 10, 'position' => 1, 'status' => 'published']);
        $course->lessons()->create(['slug' => 'draft', 'title' => 'مسودة', 'title_en' => 'Draft', 'duration_minutes' => 10, 'position' => 2, 'status' => 'draft']);
        $course->lessons()->create(['slug' => 'future', 'title' => 'لاحق', 'title_en' => 'Future', 'duration_minutes' => 10, 'position' => 3, 'status' => 'published', 'available_from' => now()->addDay()]);

        Sanctum::actingAs($student);
        $lessons = collect($this->getJson('/api/courses/'.$course->id)->assertOk()->json('data.lessons'));

        $this->assertSame(['published', 'future'], $lessons->pluck('id')->all());
        $future = $lessons->firstWhere('id', 'future');
        $this->assertTrue($future['locked']);
        $this->assertSame('scheduled', $future['lockReason']);
        $this->assertNull($future['videoUrl']);
        $this->assertSame([], $future['sections']);
    }

    public function test_admin_can_create_general_course_and_switching_scope_clears_academic_context(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Sanctum::actingAs($admin);
        $payload = $this->payload('general-new') + ['scope' => 'general'];
        $this->postJson('/api/admin/courses', $payload)->assertCreated()->assertJsonPath('data.scope', 'general');
        $this->assertDatabaseHas('courses', ['id' => 'general-new', 'scope' => 'general', 'academic_subject_id' => null, 'grade' => null, 'semester' => null]);

        $term = $this->term('grade-1', 'semester-1');
        $academic = $this->academicCourse($term, 'scope-change');
        $academic->update(['is_published' => false]);
        $this->patchJson('/api/admin/courses/'.$academic->id, ['scope' => 'general'])->assertOk();
        $this->assertDatabaseHas('courses', ['id' => $academic->id, 'scope' => 'general', 'academic_subject_id' => null, 'grade' => null, 'semester' => null]);
    }

    public function test_academic_course_requires_a_valid_academic_context(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->postJson('/api/admin/courses', $this->payload('invalid-academic') + ['scope' => 'academic', 'grade' => null, 'semester' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('academic_subject_id');
    }

    public function test_priced_general_course_is_visible_but_locked_until_purchased(): void
    {
        $student = $this->subscribedStudent($this->term('grade-1', 'semester-1'));
        $course = $this->generalCourse('paid-general');
        $course->update(['price' => 300]);
        $course->lessons()->create(['slug' => 'paid-lesson', 'title' => 'درس', 'title_en' => 'Lesson', 'duration_minutes' => 10, 'position' => 1, 'status' => 'published']);
        $access = app(StudentContentAccessService::class);

        Sanctum::actingAs($student);
        // Listed and viewable, so it can be bought; content stays locked.
        $this->assertTrue(collect($this->getJson('/api/courses')->assertOk()->json('data'))->pluck('id')->contains($course->id));
        $lesson = $this->getJson('/api/courses/'.$course->id)->assertOk()->json('data.lessons.0');
        $this->assertTrue($lesson['locked']);
        $this->assertFalse($access->canAccessCourse($student, $course));
        $this->assertFalse($access->courseIdsFor($student)->contains($course->id));
        $this->postJson('/api/courses/'.$course->id.'/lessons/paid-lesson/complete')->assertForbidden();

        $student->enrollments()->create(['course_id' => $course->id, 'enrolled_at' => now(), 'status' => 'active']);

        $this->assertTrue($access->canAccessCourse($student, $course));
        $this->assertTrue($access->courseIdsFor($student)->contains($course->id));
    }

    public function test_free_general_course_stays_open_but_respects_prerequisites(): void
    {
        $student = $this->subscribedStudent($this->term('grade-1', 'semester-1'));
        $basics = $this->generalCourse('general-basics');
        $basics->lessons()->create(['slug' => 'basics-1', 'title' => 'أساسيات', 'title_en' => 'Basics', 'duration_minutes' => 10, 'position' => 1, 'status' => 'published']);
        $advanced = $this->generalCourse('general-advanced');
        $access = app(StudentContentAccessService::class);

        $this->assertTrue($access->canAccessCourse($student, $advanced));

        $advanced->prerequisites()->create(['prerequisite_course_id' => $basics->id, 'minimum_progress' => 100]);

        $this->assertFalse($access->canAccessCourse($student, $advanced->fresh()));
    }

    private function term(string $grade, string $semester): AcademicTerm
    {
        return AcademicTerm::active()->where('code', $semester)->whereHas('grade', fn ($query) => $query->where('code', $grade))->firstOrFail();
    }

    private function subscribedStudent(AcademicTerm $term, $endsAt = null): User
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'registration_status' => 'approved']);
        $this->subscribe($student, $term, $endsAt);

        return $student;
    }

    private function subscribe(User $student, AcademicTerm $term, $endsAt = null): void
    {
        StudentSubscription::create(['student_id' => $student->id, 'subscription_plan_id' => SubscriptionPlan::firstOrFail()->id, 'academic_term_id' => $term->id, 'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => $endsAt ?? now()->addMonth()]);
    }

    private function academicCourse(AcademicTerm $term, string $id): Course
    {
        $offering = AcademicSubject::where('academic_term_id', $term->id)->firstOrFail();

        return Course::create($this->payload($id) + ['scope' => 'academic', 'academic_subject_id' => $offering->id, 'grade' => $term->grade->code, 'semester' => $term->code, 'is_published' => true]);
    }

    private function generalCourse(string $id, bool $published = true): Course
    {
        return Course::create($this->payload($id) + ['scope' => 'general', 'grade' => null, 'semester' => null, 'academic_subject_id' => null, 'is_published' => $published]);
    }

    private function payload(string $id): array
    {
        return ['id' => $id, 'title' => 'دورة', 'title_en' => 'Course', 'summary' => 'ملخص', 'summary_en' => 'Summary', 'category' => 'Programming', 'level' => 'Beginner', 'duration_minutes' => 60, 'price' => 0, 'instructor' => 'أحمد', 'instructor_en' => 'Ahmed'];
    }
}
