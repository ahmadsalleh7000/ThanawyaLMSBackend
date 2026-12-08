<?php

namespace App\Services;

use App\Models\Lesson;
use App\Models\OfflinePracticePackage;
use App\Models\Training;
use App\Models\TrainingAttempt;
use App\Models\TrainingDraft;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Practice answered without a connection. The answers stay here; the phone only gets the questions. */
class OfflinePracticeService
{
    public function __construct(
        private readonly OfflineAccessService $offline,
        private readonly StudentContentAccessService $access,
        private readonly ExamDeliveryService $delivery,
        private readonly ExamGradingService $grading,
        private readonly ExamSubmissionService $submissions,
    ) {}

    public function createPackage(User $student, Lesson $lesson, Training $training): array
    {
        $this->offline->ensureLesson($student, $lesson);
        $this->delivery->ensurePracticeOpen($training, $lesson, $student);
        $this->ensureCanAttempt($training, $student);
        $questions = $this->delivery->questions($training, $student->id);
        abort_if($questions->isEmpty(), 422, __('No enabled questions are available.'));
        $package = OfflinePracticePackage::create([
            'training_id' => $training->id, 'student_id' => $student->id,
            'question_snapshot' => $this->delivery->snapshot($questions), 'duration_minutes' => $training->duration_minutes,
        ]);

        return ['packageId' => $package->id, 'practice' => $this->delivery->practice($training, $student->id, $package->question_snapshot)];
    }

    /** One attempt per package: repeating a submission returns the first result. */
    public function submit(User $student, OfflinePracticePackage $package, array $answers, int $elapsedSeconds, string $submissionId): array
    {
        abort_unless($package->student_id === $student->id, 404);
        $training = $package->training;
        $attempt = DB::transaction(function () use ($student, $package, $training, $answers, $elapsedSeconds, $submissionId): TrainingAttempt {
            User::whereKey($student->id)->lockForUpdate()->firstOrFail();
            if ($previous = $package->refresh()->submittedAttempt) {
                return $previous;
            }
            $lesson = $training->trainable;
            abort_unless($lesson instanceof Lesson, 404);
            abort_unless($this->access->canAccessLesson($student, $lesson), 403, __('An active subscription is required.'));
            $this->delivery->ensurePracticeOpen($training, $lesson, $student);
            $this->ensureCanAttempt($training, $student);

            $attempt = $this->submissions->submit($training, $student->id, $answers, offlineDraft: $this->draft($package, $answers, $elapsedSeconds));
            $package->update(['submitted_attempt_id' => $attempt->id, 'client_submission_id' => $submissionId]);
            $score = (int) $attempt->score;
            // Creating it also sends the push notification.
            $student->userNotifications()->create([
                'type' => 'offline_practice_checked',
                'title' => 'Your practice was checked', 'title_ar' => 'تم تصحيح تدريبك',
                'message' => ($training->title_en ?: $training->title_ar).": {$score}%", 'message_ar' => "{$training->title_ar}: {$score}%",
                'action_url' => '/course-player/'.$lesson->course_id.'?'.http_build_query(['lesson' => $lesson->slug]),
                'data' => ['training_id' => $training->id, 'attempt_id' => $attempt->id],
            ]);

            return $attempt;
        });

        return $this->submissions->result($training, $attempt);
    }

    /**
     * The attempt as an online draft would look now. The app stops at the time limit, so answers sent with
     * exactly that time count; anything later is an expired draft without saved answers.
     */
    private function draft(OfflinePracticePackage $package, array $answers, int $elapsedSeconds): TrainingDraft
    {
        $questions = $this->delivery->questions($package->training, $package->student_id, $package->question_snapshot);
        $limit = $package->duration_minutes ? $package->duration_minutes * 60 : null;
        $startedAt = now()->subSeconds($elapsedSeconds);

        return new TrainingDraft([
            'training_id' => $package->training_id, 'student_id' => $package->student_id, 'question_snapshot' => $package->question_snapshot,
            'answers' => $limit !== null && $elapsedSeconds > $limit ? [] : $this->grading->normalizeAnswers($answers, $questions),
            'current_index' => $questions->count() - 1,
            'started_at' => $startedAt, 'expires_at' => $limit === null ? null : $startedAt->copy()->addSeconds($limit),
        ]);
    }

    private function ensureCanAttempt(Training $training, User $student): void
    {
        $this->delivery->ensureCanAttempt($training, $student->id);
        // A practice started online holds one of the remaining attempts.
        $left = $this->delivery->state($training, $student->id)['attemptsRemaining'];
        abort_if($left === 1 && $training->drafts()->where('student_id', $student->id)->exists(), 422, __('No attempts remaining.'));
    }
}
