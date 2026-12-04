<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CourseResource;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\TrainingAttempt;
use App\Models\User;
use App\Services\StudentContentAccessService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CourseController extends Controller
{
    public function __construct(private readonly StudentContentAccessService $access) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user('sanctum');
        $courses = ($user?->role === 'student'
            ? $this->access->visibleCoursesQuery($user)
            : Course::available())
            ->with($request->query('view') === 'catalog' ? ['lessons.unit', 'lessons.prerequisites'] : ['lessons.unit', 'lessons.assignments', 'lessons.sections', 'lessons.mediaAssets.libraryItem', 'lessons.trainings' => fn ($query) => $query->with(['quiz.questions', 'questions'])->withCount('questions')])->get();
        $this->preloadStudentProgress($courses, $user);
        $accessibleCourseIds = $user ? $this->access->courseIdsFor($user) : collect();
        $courses->each(function (Course $course) use ($user, $accessibleCourseIds): void {
            $canAccess = $accessibleCourseIds->contains($course->id);
            $this->filterStudentLessons($course, $user, $canAccess);
            $this->markLessonAccess($course, $user, $canAccess);
        });

        return CourseResource::collection($courses);
    }

    public function show(Request $request, Course $course): CourseResource
    {
        $user = $request->user('sanctum');
        abort_unless($course->is_published && ! $course->archived_at, 404);
        if ($user?->role === 'student') {
            // Seeing the details page is enough to buy a course; lesson content stays locked below.
            abort_unless($this->access->canSeeCourse($user, $course), 403, __('This course is not included in your active learning access.'));
        }
        $course->load(['lessons.unit', 'lessons.assignments', 'lessons.sections', 'lessons.mediaAssets.libraryItem', 'lessons.trainings' => fn ($query) => $query->with(['quiz.questions', 'questions'])->withCount('questions')]);
        $this->preloadStudentProgress([$course], $user);
        $canAccess = $user && $this->access->canAccessCourse($user, $course);
        $this->filterStudentLessons($course, $user, $canAccess);
        $this->markLessonAccess($course, $user, $canAccess);

        return new CourseResource($course);
    }

    /**
     * Fetches the student's exercise attempts and lesson workspaces once, so the lesson
     * payload does not run several queries per lesson and per exercise.
     */
    private function preloadStudentProgress(iterable $courses, ?User $user): void
    {
        if (! $user) {
            return;
        }
        $trainings = collect($courses)
            ->flatMap(fn (Course $course) => $course->lessons)
            ->flatMap(fn (Lesson $lesson) => $lesson->relationLoaded('trainings') ? $lesson->trainings : []);
        if ($trainings->isNotEmpty()) {
            $attempts = TrainingAttempt::whereIn('training_id', $trainings->pluck('id'))
                ->where('student_id', $user->id)->whereNotNull('submitted_at')->get()->groupBy('training_id');
            $trainings->each(fn ($training) => $training->setRelation('attempts', new EloquentCollection($attempts->get($training->id, []))));
        }
        $user->loadMissing('lessonWorkspaceStates');
    }

    private function filterStudentLessons(Course $course, $user, bool $canAccess): void
    {
        $course->setRelation('lessons', $course->lessons
            ->filter(fn (Lesson $lesson) => $lesson->status === 'published' && (! $lesson->unit || $lesson->unit->status === 'published'))
            ->sortBy(fn (Lesson $lesson) => [$lesson->unit?->position ?? -1, $lesson->position, $lesson->id])
            ->values());
    }

    private function markLessonAccess(Course $course, $user, bool $canAccess): void
    {
        $canAccess = $canAccess && $user && $this->access->canAccessCourse($user, $course);
        if ($user) {
            $user->loadMissing('lessonCompletions');
        }
        $course->loadMissing('lessons.prerequisites');
        $course->lessons->each(function ($lesson) use ($course, $user, $canAccess): void {
            $lesson->setRelation('course', $course);
            $reason = $this->access->lessonLockReason($user, $lesson, (bool) $canAccess);
            $lesson->setAttribute('lock_reason', $reason);
            $lesson->setAttribute('content_access_granted', $reason === null && $canAccess && $user);
        });
    }
}
