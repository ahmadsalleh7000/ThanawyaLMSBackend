<?php

namespace Tests\Feature\Api;

use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The course payload must not cost a few queries per lesson and per exercise:
 * a course with four times the lessons should take (almost) the same number of queries.
 */
class CourseQueryCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_detail_and_catalog_queries_do_not_grow_with_lessons_and_exercises(): void
    {
        $student = User::factory()->create(['role' => User::ROLE_STUDENT]);
        $small = $this->courseWithLessons($student, 'small-course', 2);
        $large = $this->courseWithLessons($student, 'large-course', 8);
        $this->withToken($student->createToken('query-count')->plainTextToken);

        $detailSmall = $this->countQueries(fn () => $this->getJson('/api/courses/'.$small->id)->assertOk());
        $detailLarge = $this->countQueries(fn () => $this->getJson('/api/courses/'.$large->id)->assertOk());
        $catalog = $this->countQueries(fn () => $this->getJson('/api/courses')->assertOk());

        // The preloaded attempts still pick the best score (100 beats a later 80).
        $training = $small->lessons()->first()->trainings()->first();
        $training->attempts()->create([
            'student_id' => $student->id, 'answers' => [], 'score' => 100, 'status' => 'passed',
            'started_at' => now()->subDays(2), 'submitted_at' => now()->subDays(2),
        ]);
        app('auth')->forgetGuards();
        $this->getJson('/api/courses/'.$small->id)->assertOk()
            ->assertJsonPath('data.lessons.0.trainings.0.bestAttempt.score', 100)
            ->assertJsonPath('data.lessons.0.trainings.0.policy.attemptsUsed', 2);

        // Two courses, ten lessons and twenty exercises in the catalog: bounded, not per item.
        $this->assertLessThanOrEqual($detailSmall + 2, $detailLarge, "detail: {$detailSmall} → {$detailLarge} queries");
        $this->assertLessThanOrEqual(40, $catalog, "catalog: {$catalog} queries");
    }

    private function countQueries(callable $request): int
    {
        app('auth')->forgetGuards();
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $request();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $count;
    }

    private function courseWithLessons(User $student, string $id, int $lessons): Course
    {
        $course = Course::factory()->create(['id' => $id]);
        $student->enrollments()->create(['course_id' => $course->id, 'status' => 'active', 'enrolled_at' => now()]);
        for ($position = 1; $position <= $lessons; $position++) {
            $lesson = $course->lessons()->create([
                'slug' => "{$id}-lesson-{$position}", 'title' => 'درس', 'title_en' => 'Lesson',
                'position' => $position, 'status' => 'published',
            ]);
            foreach ([1, 2] as $exercise) {
                $training = $lesson->trainings()->create([
                    'type' => 'quiz', 'title_ar' => 'تدريب', 'title_en' => 'Exercise',
                    'status' => 'published', 'position' => $exercise, 'passing_score' => 70,
                ]);
                foreach ([1, 2] as $question) {
                    $training->questions()->create([
                        'topic' => 'Basics', 'topic_ar' => 'أساسيات', 'prompt' => "Q{$question}", 'prompt_ar' => "س{$question}",
                        'options' => ['A', 'B'], 'options_ar' => ['أ', 'ب'], 'correct_option' => 0,
                        'explanation' => 'A.', 'explanation_ar' => 'أ.',
                    ]);
                }
                $training->attempts()->create([
                    'student_id' => $student->id, 'answers' => [], 'score' => 80,
                    'status' => 'passed', 'started_at' => now()->subHour(), 'submitted_at' => now()->subMinutes(30),
                ]);
            }
        }

        return $course;
    }
}
