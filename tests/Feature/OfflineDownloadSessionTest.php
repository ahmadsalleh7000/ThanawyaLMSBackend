<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\OfflineAccessGrant;
use App\Models\OfflineDownloadSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflineDownloadSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::disk('local')->put('v.mp4', '0123456789');
        $this->course = Course::factory()->create(['scope' => 'general', 'price' => 0]);
        $this->lesson = Lesson::factory()->for($this->course)->create(['status' => 'published', 'summary' => 'The summary', 'transcript' => ['Spoken words']]);
        $this->lesson->mediaAssets()->create(['kind' => 'video', 'status' => 'published', 'disk' => 'local', 'path' => 'v.mp4', 'original_name' => 'v.mp4', 'mime_type' => 'video/mp4', 'size_bytes' => 10]);
        $this->student = User::factory()->create(['role' => 'student']);
        Sanctum::actingAs($this->student);
    }

    public function test_it_returns_the_lesson_and_links_that_serve_ranges_for_ten_minutes(): void
    {
        $this->freezeSecond();
        $response = $this->start()->assertCreated()
            ->assertJsonPath('data.counted', true)
            ->assertJsonPath('data.course.id', $this->course->id)
            ->assertJsonPath('data.lesson.id', $this->lesson->slug)
            ->assertJsonPath('data.lesson.summary', 'The summary')
            ->assertJsonPath('data.lesson.transcript.0', 'Spoken words')
            ->assertJsonPath('data.files.0.bytes', 10)
            ->assertJsonPath('data.grantExpiresAt', now()->addDays(7)->toISOString());
        $url = $response->json('data.files.0.url');

        $part = $this->get($url, ['Range' => 'bytes=4-6'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 4-6/10');
        $this->assertSame('456', $part->streamedContent());
        $this->travel(11)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_the_first_download_creates_one_grant_and_a_later_one_reactivates_it(): void
    {
        $this->start()->assertCreated();
        $grant = OfflineAccessGrant::sole();
        $first = $grant->first_granted_at;
        $grant->update(['revoked_at' => now(), 'revoked_reason' => OfflineAccessGrant::REASON_ACCESS_ENDED]);

        $this->travel(3)->days();
        $this->start()->assertCreated();

        $grant = OfflineAccessGrant::sole();
        $this->assertNull($grant->revoked_at);
        $this->assertNull($grant->revoked_reason);
        $this->assertTrue($grant->first_granted_at->equalTo($first));
        $this->assertEqualsWithDelta(7, now()->diffInDays($grant->expires_at), 0.01);
    }

    public function test_fresh_links_reuse_the_session(): void
    {
        $id = $this->start()->json('data.sessionId');
        $this->travel(1)->hours();

        $url = $this->postJson("/api/offline/downloads/$id/links")->assertOk()->json('data.files.0.url');

        $this->get($url)->assertOk();
        $this->assertSame(1, OfflineDownloadSession::count());
    }

    public function test_fresh_links_stop_when_the_session_is_old_the_lesson_changed_or_access_ended(): void
    {
        $id = $this->start()->json('data.sessionId');
        $links = "/api/offline/downloads/$id/links";

        $this->lesson->update(['summary' => 'New']);
        $this->postJson($links)->assertConflict()->assertJsonPath('code', 'content_changed');
        $this->lesson->update(['summary' => 'The summary']);

        $this->course->update(['price' => 100]);
        $this->postJson($links)->assertForbidden();
        $this->course->update(['price' => 0]);

        $this->postJson($links)->assertOk();
        $this->travel(8)->days();
        $this->postJson($links)->assertNotFound();
    }

    public function test_a_session_belongs_to_one_student(): void
    {
        $id = $this->start()->json('data.sessionId');
        Sanctum::actingAs(User::factory()->create(['role' => 'student']));

        $this->postJson("/api/offline/downloads/$id/links")->assertNotFound();
        $this->postJson("/api/offline/downloads/$id/complete")->assertNotFound();
        $this->assertNull(OfflineDownloadSession::sole()->completed_at);
    }

    public function test_completing_twice_keeps_the_first_time(): void
    {
        $id = $this->start()->json('data.sessionId');
        $this->postJson("/api/offline/downloads/$id/complete")->assertOk();
        $first = OfflineDownloadSession::sole()->completed_at;
        $this->travel(1)->hours();
        $this->postJson("/api/offline/downloads/$id/complete")->assertOk();

        $this->assertTrue(OfflineDownloadSession::sole()->completed_at->equalTo($first));
    }

    public function test_an_update_is_free_only_when_the_lesson_changed(): void
    {
        $this->start('update')->assertJsonPath('data.counted', true);
        $id = $this->start()->json('data.sessionId');
        $this->postJson("/api/offline/downloads/$id/complete");

        $this->start('update')->assertJsonPath('data.counted', true);
        $this->lesson->update(['summary' => 'New']);
        $this->start('update')->assertJsonPath('data.counted', false);
    }

    public function test_it_refuses_without_access_when_locked_and_when_offline_is_off(): void
    {
        $this->start('other')->assertUnprocessable();

        $this->lesson->update(['available_from' => now()->addDay()]);
        $this->start()->assertForbidden();
        $this->lesson->update(['available_from' => null]);

        $this->course->update(['allow_offline_download' => false]);
        $this->start()->assertConflict()->assertJsonPath('code', 'offline_disabled');

        $this->course->update(['allow_offline_download' => true, 'price' => 100]);
        $this->start()->assertForbidden();
        $this->assertSame(0, OfflineDownloadSession::count());
    }

    private function start(string $reason = 'new')
    {
        return $this->postJson('/api/offline/lessons/'.$this->lesson->id.'/downloads', ['reason' => $reason]);
    }
}
