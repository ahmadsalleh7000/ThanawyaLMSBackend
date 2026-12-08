<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LessonResource;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\OfflineDownloadSession;
use App\Models\OfflinePracticePackage;
use App\Models\Training;
use App\Services\OfflineAccessService;
use App\Services\OfflinePracticeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Offline lessons for the mobile app. Contract: specs/001-offline-lessons/contracts/offline-api.md
 * in the umbrella repo.
 */
class OfflineController extends Controller
{
    public function __construct(private readonly OfflineAccessService $offline, private readonly OfflinePracticeService $practice) {}

    public function manifest(Request $request, Course $course): JsonResponse
    {
        return $this->respond($this->offline->manifest($request->user(), $course));
    }

    public function startDownload(Request $request, Lesson $lesson): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', Rule::in([OfflineDownloadSession::REASON_NEW, OfflineDownloadSession::REASON_UPDATE])]]);
        [$session, $grant, $downloadsLeft] = $this->offline->startDownload($request->user(), $lesson, $data['reason']);
        $lesson->load(['unit', 'assignments', 'trainings' => fn ($query) => $query->with(['quiz.questions', 'questions'])->withCount('questions')]);
        // startDownload() has just checked access; the resource hides lesson content without this mark.
        $lesson->setAttribute('content_access_granted', true);

        return $this->respond([
            'sessionId' => $session->id,
            'contentVersion' => $session->content_version,
            'counted' => $session->counted,
            'downloadsLeft' => $downloadsLeft,
            'course' => ['id' => $lesson->course->id, 'title' => $lesson->course->title, 'titleEn' => $lesson->course->title_en],
            'position' => $lesson->position,
            'lesson' => LessonResource::make($lesson),
            'files' => $this->offline->signedFiles($lesson),
            'grantExpiresAt' => $grant->expires_at->toISOString(),
        ], 201);
    }

    public function freshLinks(Request $request, OfflineDownloadSession $session): JsonResponse
    {
        return $this->respond(['files' => $this->offline->sessionFiles($request->user(), $session)]);
    }

    public function completeDownload(Request $request, OfflineDownloadSession $session): JsonResponse
    {
        $this->offline->completeDownload($request->user(), $session);

        return $this->respond(['sessionId' => $session->id]);
    }

    public function check(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lessons' => ['required', 'array', 'list', 'max:1000'],
            'lessons.*.courseId' => ['required', 'string', 'max:255'],
            'lessons.*.lessonId' => ['required', 'string', 'max:255'],
            'lessons.*.contentVersion' => ['required', 'string', 'max:64'],
        ]);

        return $this->respond($this->offline->check($request->user(), $data['lessons']));
    }

    public function createPracticePackage(Request $request, Lesson $lesson, Training $training): JsonResponse
    {
        return $this->respond($this->practice->createPackage($request->user(), $lesson, $training), 201);
    }

    public function submitPractice(Request $request, OfflinePracticePackage $package): JsonResponse
    {
        $data = $request->validate([
            'clientSubmissionId' => ['required', 'uuid', Rule::unique('offline_practice_packages', 'client_submission_id')->ignore($package->id)],
            'answers' => ['present', 'array'],
            'elapsedSeconds' => ['required', 'integer', 'min:0', 'max:31536000'],
        ]);

        return $this->respond(['result' => $this->practice->submit($request->user(), $package, $data['answers'], $data['elapsedSeconds'], $data['clientSubmissionId'])]);
    }

    /** The phone compares serverTime with its own clock, so every response carries it. */
    private function respond(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data, 'serverTime' => now()->toISOString()], $status);
    }
}
