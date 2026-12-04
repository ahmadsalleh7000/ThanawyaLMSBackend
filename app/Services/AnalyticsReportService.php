<?php

namespace App\Services;

use App\Models\AssessmentAttempt;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonCompletion;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AnalyticsReportService
{
    public function generate(int $days): array
    {
        $end = CarbonImmutable::now()->endOfDay();
        $start = $end->subDays($days - 1)->startOfDay();
        // Counted in SQL: loading every row of a 365-day period into PHP ran out of memory.
        $period = fn ($query, string $column) => $query->whereBetween($column, [$start, $end]);
        $enrollments = $period(Enrollment::query(), 'enrolled_at')->count();
        $completions = $period(LessonCompletion::query(), 'completed_at')->count();
        $attempts = $period(AssessmentAttempt::query(), 'submitted_at')->toBase()
            ->selectRaw('COUNT(*) as total, AVG(score) as average, SUM(CASE WHEN passed THEN 1 ELSE 0 END) as passed')->first();
        $certificates = $period(Certificate::query(), 'issued_at')->count();
        $paid = $period(Order::where('status', 'completed'), 'paid_at');
        $activeLearners = DB::query()->fromSub(
            $period(LessonCompletion::query(), 'completed_at')->select('user_id')->toBase()
                ->union($period(AssessmentAttempt::query(), 'submitted_at')->select('user_id')->toBase()),
            'learners',
        )->count();
        $total = (int) $attempts->total;

        return [
            'period' => ['days' => $days, 'start' => $start, 'end' => $end],
            'metrics' => [
                'newStudents' => $period(User::students(), 'created_at')->count(),
                'enrollments' => $enrollments,
                'revenue' => (float) (clone $paid)->sum('amount'),
                'activeLearners' => $activeLearners,
                'lessonCompletions' => $completions,
                'assessmentAttempts' => $total,
                'averageScore' => $total ? round((float) $attempts->average, 1) : 0,
                'passRate' => $total ? round(((int) $attempts->passed / $total) * 100, 1) : 0,
                'certificates' => $certificates,
                'certificateRate' => $enrollments ? min(100, round(($certificates / $enrollments) * 100, 1)) : 0,
            ],
            'trend' => $this->trend(
                $start,
                $end,
                $this->perDay($period(Enrollment::query(), 'enrolled_at'), 'enrolled_at', 'COUNT(*)'),
                $this->perDay($paid, 'paid_at', 'SUM(amount)'),
                $this->perDay($period(LessonCompletion::query(), 'completed_at'), 'completed_at', 'COUNT(*)'),
            ),
            'topCourses' => Course::query()->withCount(['enrollments' => fn ($query) => $query->whereBetween('enrolled_at', [$start, $end])])->orderByDesc('enrollments_count')->limit(6)->get(['id', 'title', 'title_en']),
            'lowEngagementLessons' => Lesson::query()->with('course:id,title')->withCount(['completions' => fn ($query) => $query->whereBetween('completed_at', [$start, $end])])->whereHas('course', fn ($query) => $query->notArchived())->orderBy('completions_count')->orderBy('position')->limit(6)->get(),
        ];
    }

    /** Date (Y-m-d) => value, computed by the database. */
    private function perDay($query, string $column, string $aggregate): Collection
    {
        return $query->toBase()->selectRaw("DATE({$column}) as day, {$aggregate} as value")->groupBy('day')->pluck('value', 'day');
    }

    private function trend(CarbonImmutable $start, CarbonImmutable $end, Collection $enrollmentsByDay, Collection $paymentsByDay, Collection $completionsByDay): Collection
    {
        $maximum = 0;
        $points = collect();

        for ($date = $start; $date->lte($end); $date = $date->addDay()) {
            $key = $date->toDateString();
            $point = [
                'date' => $date,
                'label' => $date->format('d/m'),
                'enrollments' => (int) $enrollmentsByDay->get($key, 0),
                'revenue' => (float) $paymentsByDay->get($key, 0),
                'completions' => (int) $completionsByDay->get($key, 0),
            ];
            $maximum = max($maximum, $point['enrollments'], $point['completions']);
            $points->push($point);
        }

        return $points->map(fn (array $point) => $point + [
            'enrollmentHeight' => $maximum ? max(4, (int) round(($point['enrollments'] / $maximum) * 100)) : 4,
            'completionHeight' => $maximum ? max(4, (int) round(($point['completions'] / $maximum) * 100)) : 4,
        ]);
    }
}
