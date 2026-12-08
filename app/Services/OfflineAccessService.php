<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\MediaAsset;
use App\Models\OfflineAccessGrant;
use App\Models\OfflineDownloadSession;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class OfflineAccessService
{
    public const STATUS_ACTIVE = 'active';

    public const GRANT_DAYS = 7;

    public const SESSION_DAYS = 7;

    /** Counted downloads of one lesson per student in LIMIT_DAYS (FR-005a). */
    public const DOWNLOAD_LIMIT = 5;

    public const LIMIT_DAYS = 30;

    public function __construct(private readonly StudentContentAccessService $access) {}

    /**
     * STATUS_ACTIVE, or the OfflineAccessGrant reason why this course may not stay on the phone.
     */
    public function courseStatus(User $user, Course $course): string
    {
        return match (true) {
            ! $user->isEligibleForAccess() => OfflineAccessGrant::REASON_ACCOUNT_INACTIVE,
            ! $course->is_published || $course->archived_at !== null => OfflineAccessGrant::REASON_COURSE_ARCHIVED,
            ! $course->allow_offline_download => OfflineAccessGrant::REASON_OFFLINE_DISABLED,
            ! $this->access->canAccessCourse($user, $course) => OfflineAccessGrant::REASON_ACCESS_ENDED,
            default => self::STATUS_ACTIVE,
        };
    }

    /**
     * Changes only when something a phone downloads changes. Not based on the lesson's updated_at:
     * reordering lessons touches it, and every phone would download the lesson again.
     */
    public function contentVersion(Lesson $lesson): string
    {
        $lesson->loadMissing(['mediaAssets.libraryItem', 'sections', 'trainings']);

        return hash('sha256', json_encode([
            $lesson->only([
                'title', 'title_en', 'video_url', 'objectives', 'key_points', 'summary', 'transcript', 'transcript_en', 'captions',
                'content_pdf_enabled', 'content_pdf_media_id', 'content_pdf_url', 'content_pdf_title', 'content_pdf_description',
                'workbook_enabled', 'allow_pdf_download', 'completion_rules',
            ]),
            $lesson->sections->sortBy('id')->map->only(['id', 'type', 'title', 'content', 'sort_order', 'settings'])->values(),
            $lesson->mediaAssets->filter->isAvailable()->sortBy('id')->map->only(['id', 'kind', 'path', 'size_bytes'])->values(),
            $lesson->trainings->where('status', 'published')->sortBy('id')->map(fn ($training) => [$training->id, $training->updated_at?->getTimestamp()])->values(),
        ], JSON_THROW_ON_ERROR));
    }

    public function manifest(User $user, Course $course): array
    {
        $this->ensureCourse($user, $course);
        $course->load(['lessons.unit', 'lessons.prerequisites', 'lessons.sections', 'lessons.mediaAssets.libraryItem', 'lessons.trainings']);
        $lessons = $course->lessons
            ->filter(fn (Lesson $lesson) => $this->access->lessonLockReason($user, $lesson, true) === null)
            ->sortBy(fn (Lesson $lesson) => [$lesson->unit?->position ?? -1, $lesson->position, $lesson->id])
            ->map(function (Lesson $lesson): array {
                $files = $this->files($lesson);

                return [
                    'lessonId' => $lesson->slug,
                    'databaseId' => $lesson->id,
                    'contentVersion' => $this->contentVersion($lesson),
                    'bytes' => (int) $files->sum('bytes'),
                    'externalVideo' => filled($lesson->video_url),
                    'files' => $files,
                ];
            })->values();

        return ['courseId' => $course->id, 'totalBytes' => $lessons->sum('bytes'), 'lessons' => $lessons];
    }

    /**
     * @return array{0: OfflineDownloadSession, 1: OfflineAccessGrant, 2: int} The session, the grant and the downloads left.
     */
    public function startDownload(User $user, Lesson $lesson, string $reason): array
    {
        $this->ensureLesson($user, $lesson);
        $version = $this->contentVersion($lesson);

        return DB::transaction(function () use ($user, $lesson, $reason, $version): array {
            // One start at a time per student, or parallel requests could all pass the limit.
            User::whereKey($user->id)->lockForUpdate()->first();
            $lastVersion = OfflineDownloadSession::whereBelongsTo($user)->whereBelongsTo($lesson)
                ->whereNotNull('completed_at')->latest('completed_at')->value('content_version');
            // The server decides: an "update" is free only when the content really changed.
            $counted = $reason !== OfflineDownloadSession::REASON_UPDATE || $lastVersion === null || $lastVersion === $version;
            $recent = OfflineDownloadSession::whereBelongsTo($user)->whereBelongsTo($lesson)->where('counted', true)
                ->where('created_at', '>', now()->subDays(self::LIMIT_DAYS))->latest()->limit(self::DOWNLOAD_LIMIT)->pluck('created_at');
            if ($counted && $recent->count() >= self::DOWNLOAD_LIMIT) {
                $this->refuseOverLimit($recent->last()->copy()->addDays(self::LIMIT_DAYS));
            }
            $session = OfflineDownloadSession::create(['user_id' => $user->id, 'lesson_id' => $lesson->id, 'content_version' => $version, 'reason' => $reason, 'counted' => $counted]);

            return [$session, $this->confirmGrant($user, $lesson->course), max(0, self::DOWNLOAD_LIMIT - $recent->count() - (int) $counted)];
        });
    }

    /**
     * Confirms or ends access to the lessons a phone holds. Every course and lesson asked about gets an answer.
     *
     * @param  list<array{courseId: string, lessonId: string, contentVersion: string}>  $held
     */
    public function check(User $user, array $held): array
    {
        $held = collect($held)->groupBy('courseId');
        $courses = Course::whereKey($held->keys())->get()->keyBy('id');
        $answers = ['courses' => [], 'lessons' => []];
        foreach ($held as $courseId => $lessons) {
            $course = $courses->get($courseId);
            $status = $course ? $this->courseStatus($user, $course) : OfflineAccessGrant::REASON_COURSE_ARCHIVED;
            if ($status !== self::STATUS_ACTIVE) {
                OfflineAccessGrant::whereBelongsTo($user)->where('course_id', $courseId)->whereNull('revoked_at')
                    ->update(['revoked_at' => now(), 'revoked_reason' => $status]);
                $answers['courses'][] = ['courseId' => (string) $courseId, 'status' => 'revoked', 'reason' => $status, 'message' => $this->revokedMessage($status)];

                continue;
            }
            $answers['courses'][] = ['courseId' => (string) $courseId, 'status' => self::STATUS_ACTIVE, 'grantExpiresAt' => $this->confirmGrant($user, $course)->expires_at->toISOString()];
            $current = $course->lessons()->whereIn('slug', $lessons->pluck('lessonId'))
                ->with(['unit', 'prerequisites', 'sections', 'mediaAssets.libraryItem', 'trainings'])->get()->keyBy('slug');
            foreach ($lessons as $item) {
                $lesson = $current->get($item['lessonId']);
                $version = $lesson && $this->access->lessonLockReason($user, $lesson, true) === null ? $this->contentVersion($lesson) : null;
                $answers['lessons'][] = ['courseId' => (string) $courseId, 'lessonId' => $item['lessonId']] + match ($version) {
                    null => ['status' => 'removed'],
                    $item['contentVersion'] => ['status' => 'current'],
                    default => ['status' => 'updated', 'contentVersion' => $version, 'bytes' => (int) $this->files($lesson)->sum('bytes')],
                };
            }
        }

        return $answers;
    }

    /** Files of a session that is still usable, with fresh 10-minute links. Never counts as a download. */
    public function sessionFiles(User $user, OfflineDownloadSession $session): Collection
    {
        abort_unless($session->user_id === $user->id && $session->created_at->gt(now()->subDays(self::SESSION_DAYS)), 404);
        $this->ensureLesson($user, $session->lesson);
        // Mixing chunks of two versions would produce a broken file; the app starts again instead.
        if ($session->content_version !== $this->contentVersion($session->lesson)) {
            abort(response()->json(['code' => 'content_changed', 'message' => __('This lesson was updated. Download it again.')], 409));
        }

        return $this->signedFiles($session->lesson);
    }

    public function completeDownload(User $user, OfflineDownloadSession $session): void
    {
        abort_unless($session->user_id === $user->id, 404);
        if (! $session->completed_at) {
            $session->update(['completed_at' => now()]);
        }
    }

    public function signedFiles(Lesson $lesson): Collection
    {
        return $this->files($lesson)->map(fn (array $file) => $file + [
            'url' => URL::temporarySignedRoute('media.stream', now()->addMinutes(10), ['media' => $file['mediaId'], 'download' => 0]),
        ]);
    }

    /**
     * What a phone stores besides the lesson text: the uploaded video (players ignore it when the lesson has
     * a video link), images used in the text, and PDFs where the teacher allows downloading them.
     */
    private function files(Lesson $lesson): Collection
    {
        $lesson->loadMissing(['mediaAssets.libraryItem', 'sections']);
        $assets = $lesson->mediaAssets->filter->isAvailable();
        $images = $lesson->sections->filter(fn ($section) => $section->type === 'image' && $section->visibleOnWeb())
            ->map(fn ($section) => (int) data_get($section->content, 'image.media_asset_id'));
        $video = filled($lesson->video_url) ? null : $assets->firstWhere('kind', 'video');

        return $assets->map(fn (MediaAsset $asset) => match (true) {
            $asset->is($video) => $this->file('video', $asset),
            $asset->mime_type === 'application/pdf' && $lesson->allow_pdf_download => $this->file('pdf', $asset),
            str_starts_with((string) $asset->mime_type, 'image/') && $images->contains($asset->id) => $this->file('image', $asset),
            default => null,
        })->filter()->values();
    }

    private function file(string $kind, MediaAsset $asset): array
    {
        return ['kind' => $kind, 'mediaId' => $asset->id, 'mimeType' => $asset->mime_type, 'bytes' => (int) $asset->size_bytes];
    }

    private function refuseOverLimit(CarbonInterface $availableAt): never
    {
        abort(response()->json([
            'code' => 'download_limit',
            'message' => __('You have reached the download limit for this lesson. You can download it again on :date.', ['date' => $availableAt->toDateString()]),
            'availableAt' => $availableAt->toISOString(),
        ], 429, ['Retry-After' => (int) ceil(now()->diffInSeconds($availableAt))]));
    }

    private function confirmGrant(User $user, Course $course): OfflineAccessGrant
    {
        $confirmed = ['confirmed_at' => now(), 'expires_at' => now()->addDays(self::GRANT_DAYS), 'revoked_at' => null, 'revoked_reason' => null];
        $grant = OfflineAccessGrant::createOrFirst(['user_id' => $user->id, 'course_id' => $course->id], $confirmed + ['first_granted_at' => now()]);
        $grant->update($confirmed);

        return $grant;
    }

    private function revokedMessage(string $reason): string
    {
        return match ($reason) {
            OfflineAccessGrant::REASON_COURSE_ARCHIVED => __('This course is no longer available, so its downloads were removed.'),
            OfflineAccessGrant::REASON_OFFLINE_DISABLED => __('Offline download was turned off for this course, so its downloads were removed.'),
            OfflineAccessGrant::REASON_ACCOUNT_INACTIVE => __('Your account is not active, so your downloads were removed.'),
            default => __('Your access to this course has ended, so its downloads were removed.'),
        };
    }

    public function ensureLesson(User $user, Lesson $lesson): void
    {
        $this->ensureCourse($user, $lesson->course);
        abort_if($this->access->lessonLockReason($user, $lesson, true) !== null, 403, __('This lesson is not available to you yet.'));
    }

    private function ensureCourse(User $user, Course $course): void
    {
        $status = $this->courseStatus($user, $course);
        if ($status === OfflineAccessGrant::REASON_OFFLINE_DISABLED) {
            abort(response()->json(['code' => $status, 'message' => __('Offline download is turned off for this course.')], 409));
        }
        abort_unless($status === self::STATUS_ACTIVE, 403, __('An active subscription is required.'));
    }
}
