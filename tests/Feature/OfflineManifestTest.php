<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflineManifestTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->course = Course::factory()->create(['scope' => 'general', 'price' => 0]);
        $this->lesson = Lesson::factory()->for($this->course)->create(['slug' => 'vars', 'status' => 'published']);
        Sanctum::actingAs(User::factory()->create(['role' => 'student']));
    }

    public function test_it_lists_lessons_with_files_and_sizes(): void
    {
        $video = $this->media('video', 'video/mp4', 1000);
        $pdf = $this->media('lesson_pdf', 'application/pdf', 200);
        $image = $this->media('resource', 'image/png', 30);
        $this->media('resource', 'application/zip', 9999);
        $this->media('resource', 'image/png', 9999);
        $this->media('resource', 'application/pdf', 9999, ['status' => 'draft']);
        $this->lesson->sections()->create(['type' => 'image', 'title' => 'x', 'content' => ['image' => ['media_asset_id' => $image]], 'sort_order' => 1]);

        $response = $this->manifest()->assertOk()
            ->assertJsonPath('data.courseId', $this->course->id)
            ->assertJsonPath('data.totalBytes', 1230)
            ->assertJsonPath('data.lessons.0.lessonId', 'vars')
            ->assertJsonPath('data.lessons.0.databaseId', $this->lesson->id)
            ->assertJsonPath('data.lessons.0.bytes', 1230)
            ->assertJsonPath('data.lessons.0.externalVideo', false)
            ->assertJsonStructure(['serverTime', 'data' => ['lessons' => [['contentVersion']]]]);
        $this->assertSame(
            [$video => 'video', $pdf => 'pdf', $image => 'image'],
            collect($response->json('data.lessons.0.files'))->pluck('kind', 'mediaId')->all(),
        );
    }

    public function test_a_video_link_needs_internet_and_the_rest_downloads(): void
    {
        $this->media('video', 'video/mp4', 1000);
        $this->media('resource', 'application/pdf', 200);
        foreach (['https://www.youtube.com/watch?v=x', 'https://vimeo.com/1', 'https://drive.google.com/file/d/1', 'https://cdn.example.com/a.mp4'] as $url) {
            $this->lesson->update(['video_url' => $url]);
            $this->manifest()->assertJsonPath('data.lessons.0.externalVideo', true)
                ->assertJsonCount(1, 'data.lessons.0.files')
                ->assertJsonPath('data.lessons.0.files.0.kind', 'pdf');
        }
    }

    public function test_pdfs_are_left_out_when_the_teacher_does_not_allow_download(): void
    {
        $this->media('lesson_pdf', 'application/pdf', 200);
        $this->lesson->update(['allow_pdf_download' => false]);

        $this->manifest()->assertOk()->assertJsonPath('data.lessons.0.files', [])->assertJsonPath('data.totalBytes', 0);
    }

    public function test_locked_lessons_are_left_out(): void
    {
        Lesson::factory()->for($this->course)->create(['status' => 'draft', 'position' => 2]);
        Lesson::factory()->for($this->course)->create(['status' => 'published', 'position' => 3, 'available_from' => now()->addDay()]);
        Lesson::factory()->for($this->course)->create(['status' => 'published', 'position' => 4])
            ->prerequisites()->create(['prerequisite_lesson_id' => $this->lesson->id]);

        $this->manifest()->assertOk()->assertJsonCount(1, 'data.lessons');
    }

    public function test_no_access_is_forbidden_and_a_disabled_course_is_a_conflict(): void
    {
        $this->course->update(['allow_offline_download' => false]);
        $this->manifest()->assertConflict()->assertJsonPath('code', 'offline_disabled');

        $this->course->update(['allow_offline_download' => true, 'price' => 250]);
        $this->manifest()->assertForbidden();
    }

    private function manifest()
    {
        return $this->getJson('/api/offline/courses/'.$this->course->id.'/manifest');
    }

    private function media(string $kind, string $mime, int $bytes, array $extra = []): int
    {
        return $this->lesson->mediaAssets()->create($extra + ['kind' => $kind, 'status' => 'published', 'disk' => 'local', 'path' => uniqid(), 'original_name' => 'file', 'mime_type' => $mime, 'size_bytes' => $bytes])->id;
    }
}
