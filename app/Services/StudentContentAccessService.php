<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CoursePrerequisite;
use App\Models\Lesson;
use App\Models\LessonPrerequisite;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class StudentContentAccessService
{
    /**
     * The students who can study this course: an active enrollment, or an active subscription
     * to the term that holds it (subscription students have no enrollment rows).
     */
    public function learnersQuery(Course $course): Builder
    {
        $subject = $course->isGeneral() ? null : $course->academicSubject;
        $termId = $subject?->is_active ? $subject->academic_term_id : null;

        return User::students()->where(fn (Builder $learners) => $learners
            ->whereHas('enrollments', fn (Builder $enrollments) => $enrollments->active()->where('course_id', $course->id))
            ->when($termId, fn (Builder $query) => $query->orWhereHas('studentSubscriptions', fn (Builder $subscriptions) => $subscriptions->active()->where('academic_term_id', $termId))));
    }

    public function courseIdsFor(User $user): Collection
    {
        if ($user->isAdmin()) {
            return Course::available()->pluck('id');
        }

        if (! $user->isEligibleForAccess()) {
            return collect();
        }

        $direct = $user->enrollments()->active()->pluck('course_id');
        // Priced general courses are sold like any paid course: they arrive through $direct.
        $general = Course::available()->general()->where('price', '<=', 0)->pluck('id');
        $termIds = $user->studentSubscriptions()->active()->pluck('academic_term_id');
        $scoped = Course::available()->academic()->whereHas('academicSubject', fn (Builder $subject) => $subject->whereIn('academic_term_id', $termIds)->where('is_active', true))->pluck('id');

        return $direct->merge($general)->merge($scoped)->unique()->values();
    }

    public function visibleCoursesQuery(User $user): Builder
    {
        $query = Course::available();
        if ($user->isAdmin()) {
            return $query;
        }
        if (! $user->isEligibleForAccess()) {
            return $query->whereRaw('1 = 0');
        }

        $directIds = $user->enrollments()->active()->select('course_id');
        $termIds = $user->studentSubscriptions()->active()->select('academic_term_id');

        return $query->where(function (Builder $audience) use ($directIds, $termIds): void {
            $audience->where('scope', 'general')
                ->orWhereIn('id', $directIds)
                ->orWhere(function (Builder $academic) use ($termIds): void {
                    $academic->where('scope', 'academic')->whereHas('academicSubject', fn (Builder $subject) => $subject
                        ->where('is_active', true)->whereIn('academic_term_id', $termIds));
                });
        });
    }

    /** Whether the course is in this student's catalog (details page included); content access is separate. */
    public function canSeeCourse(User $user, Course $course): bool
    {
        return $this->visibleCoursesQuery($user)->whereKey($course->getKey())->exists();
    }

    public function canAccessCourse(User $user, Course $course): bool
    {
        if (! $user->isEligibleForAccess() || ! $course->is_published || $course->archived_at) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        if (! $this->prerequisitesMet($user, $course)) {
            return false;
        }
        // Free general courses are open to every eligible student; priced ones need an enrollment,
        // which is only created after a verified payment.
        if ($course->isGeneral() && (float) $course->price <= 0) {
            return true;
        }
        if ($user->enrollments()->active()->where('course_id', $course->id)->exists()) {
            return true;
        }

        return $course->academic_subject_id !== null && $user->studentSubscriptions()->active()
            ->where('academic_term_id', $course->academicSubject()->where('is_active', true)->value('academic_term_id'))->exists();
    }

    public function prerequisitesMet(User $user, Course $course): bool
    {
        return $course->prerequisites()->with('prerequisiteCourse.lessons')->get()->every(function (CoursePrerequisite $rule) use ($user): bool {
            $lessons = $rule->prerequisiteCourse->lessons;
            if ($lessons->isEmpty()) {
                return true;
            }
            $completed = $user->lessonCompletions()->whereIn('lesson_id', $lessons->pluck('id'))->count();

            return ($completed / $lessons->count()) * 100 >= $rule->minimum_progress;
        });
    }

    public function canAccessLesson(User $user, Lesson $lesson): bool
    {
        $lesson->loadMissing('course');
        if (! $this->canAccessCourse($user, $lesson->course)) {
            return false;
        }

        $unitAvailable = ! $lesson->unit_id || ($lesson->unit?->status === 'published'
            && (! $lesson->unit->available_from || $lesson->unit->available_from->isPast())
            && (! $lesson->unit->available_until || $lesson->unit->available_until->isFuture()));

        $prerequisitesMet = $lesson->prerequisites()->get()->every(fn (LessonPrerequisite $rule) => $user->lessonCompletions()->where('lesson_id', $rule->prerequisite_lesson_id)->exists());

        return $prerequisitesMet && $unitAvailable && $lesson->status === 'published'
            && (! $lesson->available_from || $lesson->available_from->isPast())
            && (! $lesson->available_until || $lesson->available_until->isFuture());
    }

    public function canAccessMedia(User $user, MediaAsset $media): bool
    {
        $media->loadMissing('lesson.course');

        return $this->canAccessLesson($user, $media->lesson)
            && $media->status === 'published'
            && (! $media->available_from || $media->available_from->isPast())
            && (! $media->available_until || $media->available_until->isFuture());
    }

    public function lessonLockReason(?User $user, Lesson $lesson, ?bool $courseAccess = null): ?string
    {
        if ($lesson->status !== 'published' || ($lesson->unit && $lesson->unit->status !== 'published')) {
            return 'unpublished';
        }
        if ($lesson->available_from?->isFuture() || $lesson->unit?->available_from?->isFuture()) {
            return 'scheduled';
        }
        if ($lesson->available_until?->isPast() || $lesson->unit?->available_until?->isPast()) {
            return 'expired';
        }
        if ($lesson->is_preview || ! $user) {
            return $lesson->is_preview ? null : 'subscription';
        }
        if (! ($courseAccess ?? $this->canAccessCourse($user, $lesson->course))) {
            return 'subscription';
        }
        if ($lesson->prerequisites->contains(fn ($rule) => ! $user->lessonCompletions->contains('lesson_id', $rule->prerequisite_lesson_id))) {
            return 'prerequisite';
        }

        return null;
    }
}
