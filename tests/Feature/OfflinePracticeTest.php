<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\OfflinePracticePackage;
use App\Models\Training;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflinePracticeTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private Lesson $lesson;

    private Training $training;

    /** @var list<int> */
    private array $questions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->course = Course::factory()->create(['scope' => 'general', 'price' => 0]);
        $this->lesson = Lesson::factory()->for($this->course)->create(['status' => 'published']);
        $this->training = $this->lesson->trainings()->create(['title_ar' => 'اختبار', 'title_en' => 'Quiz', 'type' => 'quiz', 'position' => 1, 'status' => 'published', 'duration_minutes' => 5, 'passing_score' => 70]);
        $this->questions = collect([1, 2])->map(fn ($n) => $this->training->questions()->create([
            'type' => 'single_choice', 'prompt' => "Q$n", 'prompt_ar' => "س$n", 'topic' => 'Basics', 'topic_ar' => 'أساسيات', 'options' => ['Yes', 'No'], 'options_ar' => ['نعم', 'لا'],
            'correct_option' => 0, 'is_active' => true, 'explanation' => 'SECRET-WHY', 'explanation_ar' => 'SECRET-WHY',
        ])->id)->all();
        $this->student = User::factory()->create(['role' => 'student']);
        Sanctum::actingAs($this->student);
        $this->freezeSecond();
    }

    public function test_a_package_has_the_questions_but_no_answers(): void
    {
        $response = $this->createPackage()->assertCreated()
            ->assertJsonPath('data.practice.id', $this->training->id)
            ->assertJsonPath('data.practice.duration', 5)
            ->assertJsonCount(2, 'data.practice.questions')
            ->assertJsonPath('data.practice.questions.0.options', ['Yes', 'No']);

        foreach (['SECRET-WHY', 'correct', 'explanation', 'snapshot'] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $response->getContent());
        }
        $this->assertSame(0, $this->training->drafts()->count());
    }

    public function test_a_submission_is_graded_once_and_announced_once(): void
    {
        $package = $this->package();
        $this->travel(3)->days();
        $id = (string) Str::uuid();

        $first = $this->submit($package, [0, 0], 120, $id)->assertOk()->assertJsonPath('data.result.score', 100)->assertJsonPath('data.result.passed', true)
            ->assertJsonPath('data.result.review.0.explanation', 'SECRET-WHY')->json('data.result');
        // The same request again, and another one for the same package.
        $this->submit($package, [0, 0], 120, $id)->assertOk()->assertJsonPath('data.result.attemptId', $first['attemptId']);
        $this->submit($package, [1, 1], 120)->assertOk()->assertJsonPath('data.result.score', 100);

        $attempt = $this->training->attempts()->sole();
        $this->assertTrue($attempt->started_at->equalTo(now()->subSeconds(120)));
        $this->assertNotNull($this->student->lessonWorkspaceStates()->sole()->practice_passed_at);
        $notification = $this->student->userNotifications()->sole();
        $this->assertSame(['Quiz: 100%', 'اختبار: 100%'], [$notification->message, $notification->message_ar]);
    }

    public function test_time_is_limited_as_when_the_package_was_made(): void
    {
        $onTime = $this->package();
        $late = $this->package();
        $this->training->update(['duration_minutes' => 1, 'require_all_answers' => true]);

        // Stopped by the limit: like an expired draft, missing answers are allowed.
        $this->submit($onTime, [0], 300)->assertOk()->assertJsonPath('data.result.score', 50);
        $this->submit($late, [0, 0], 301)->assertOk()->assertJsonPath('data.result.score', 0);
        $this->submit($this->package(), [0], 30)->assertUnprocessable();
    }

    public function test_questions_are_graded_as_they_were_downloaded(): void
    {
        $this->training->update(['randomize_options' => true, 'allow_question_navigation' => false]);
        $practice = $this->createPackage()->json('data');
        $answers = collect($practice['practice']['questions'])->mapWithKeys(fn ($q) => [$q['id'] => array_search('Yes', $q['options'])])->all();
        $this->training->questions()->update(['correct_option' => 1]);

        $this->postJson("/api/offline/practice-packages/{$practice['packageId']}/submissions", ['clientSubmissionId' => Str::uuid(), 'answers' => $answers, 'elapsedSeconds' => 10])
            ->assertOk()->assertJsonPath('data.result.score', 100);
    }

    public function test_attempt_rules_apply_to_packages_and_submissions(): void
    {
        $this->training->update(['max_retries' => 0]);
        [$one, $two, $three] = [$this->package(), $this->package(), $this->package()];

        // Started online: that is the only attempt, and it stays untouched.
        $online = "/api/courses/{$this->course->id}/lessons/{$this->lesson->slug}/practice/{$this->training->id}";
        $this->postJson("$online/start")->assertOk();
        $this->submit($one, [0, 0], 10)->assertUnprocessable();
        $this->assertSame(1, $this->training->drafts()->count());

        $this->training->drafts()->delete();
        $this->submit($two, [1, 1], 10)->assertOk();
        $this->submit($three, [0, 0], 10)->assertUnprocessable()->assertJsonPath('message', 'No attempts remaining.');
        $this->createPackage()->assertUnprocessable();
        $this->assertSame(1, $this->training->attempts()->count());
    }

    public function test_access_is_checked_again_at_submission(): void
    {
        $package = $this->package();
        $this->course->update(['allow_offline_download' => false]);
        $this->createPackage()->assertConflict();
        $this->course->update(['price' => 100]);

        $this->submit($package, [0, 0], 10)->assertForbidden();
        $this->assertSame(0, $this->training->attempts()->count());

        // Turning downloads off does not throw away work that is already done.
        $this->course->update(['price' => 0]);
        $this->submit($package, [0, 0], 10)->assertOk();
    }

    public function test_packages_are_private_and_belong_to_their_lesson(): void
    {
        $package = $this->package();
        $other = Lesson::factory()->for($this->course)->create(['status' => 'published', 'position' => 99]);
        $this->postJson("/api/offline/lessons/{$other->id}/practice/{$this->training->id}/packages")->assertNotFound();

        $id = (string) Str::uuid();
        $this->submit($package, [0, 0], 10, $id)->assertOk();
        $this->submit($this->package(), [0, 0], 10, $id)->assertUnprocessable();

        Sanctum::actingAs(User::factory()->create(['role' => 'student']));
        $this->submit($package, [0, 0], 10)->assertNotFound();
        $this->assertSame(2, OfflinePracticePackage::count());
    }

    private function createPackage()
    {
        return $this->postJson("/api/offline/lessons/{$this->lesson->id}/practice/{$this->training->id}/packages");
    }

    private function package(): string
    {
        return $this->createPackage()->assertCreated()->json('data.packageId');
    }

    private function submit(string $package, array $answers, int $elapsed, ?string $id = null)
    {
        $byQuestion = array_combine(array_slice($this->questions, 0, count($answers)), $answers);

        return $this->postJson("/api/offline/practice-packages/$package/submissions", ['clientSubmissionId' => $id ?? (string) Str::uuid(), 'answers' => $byQuestion, 'elapsedSeconds' => $elapsed]);
    }
}
