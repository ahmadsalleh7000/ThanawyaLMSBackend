<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['training_id', 'student_id', 'question_snapshot', 'duration_minutes', 'submitted_attempt_id', 'client_submission_id'])]
class OfflinePracticePackage extends Model
{
    use HasUuids;

    // Holds the correct answers: it must never reach a response.
    protected $hidden = ['question_snapshot'];

    protected function casts(): array
    {
        return ['question_snapshot' => 'array', 'duration_minutes' => 'integer'];
    }

    public function training(): BelongsTo
    {
        return $this->belongsTo(Training::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function submittedAttempt(): BelongsTo
    {
        return $this->belongsTo(TrainingAttempt::class, 'submitted_attempt_id');
    }
}
