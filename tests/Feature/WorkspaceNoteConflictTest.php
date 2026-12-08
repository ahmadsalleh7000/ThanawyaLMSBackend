<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonWorkspaceState;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkspaceNoteConflictTest extends TestCase
{
    use RefreshDatabase;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $course = Course::factory()->create(['scope' => 'general', 'price' => 0]);
        $lesson = Lesson::factory()->for($course)->create(['status' => 'published']);
        Sanctum::actingAs(User::factory()->create(['role' => 'student']));
        $this->url = "/api/courses/{$course->id}/lessons/{$lesson->slug}/workspace";
        $this->travelTo('2026-12-08 10:00:00');
    }

    public function test_both_texts_are_kept_and_repeating_the_request_changes_nothing(): void
    {
        $this->save(['note' => 'Start'])->assertJsonMissingPath('noteMerged');
        $this->save(['note' => 'Web text']);

        $both = "Web text\n\n--- Edited offline on phone (2026-12-08) ---\nPhone text";
        $this->save(['note' => 'Phone text', 'note_base' => 'Start'])->assertJsonPath('noteMerged', true)->assertJsonPath('data.note', $both);
        $this->save(['note' => 'Phone text', 'note_base' => 'Start'])->assertJsonPath('noteMerged', false)->assertJsonPath('data.note', $both);
    }

    public function test_the_mark_is_in_the_students_language(): void
    {
        $this->save(['note' => 'نص الموقع']);
        $note = $this->withHeader('Accept-Language', 'ar')->save(['note' => 'نص الهاتف', 'note_base' => ''])->json('data.note');

        $this->assertStringContainsString('عُدّل دون اتصال على الهاتف (2026-12-08)', $note);
    }

    public function test_an_unchanged_note_is_simply_replaced_even_when_other_progress_was_saved(): void
    {
        $this->save(['note' => 'Start']);
        $this->travel(1)->hours();
        $this->save(['playback_seconds' => 50, 'is_bookmarked' => true]);

        $this->save(['note' => 'Different', 'note_base' => 'Start'])->assertJsonPath('data.note', 'Different')->assertJsonPath('noteMerged', false);
        $this->save(['note' => '', 'note_base' => 'Different'])->assertJsonPath('data.note', '');
        $this->save(['note' => 'First', 'note_base' => ''])->assertJsonPath('data.note', 'First');
    }

    public function test_deleting_offline_does_not_delete_what_was_written_elsewhere(): void
    {
        $this->save(['note' => 'Start']);
        $this->save(['note' => 'Web text']);

        $this->save(['note' => '', 'note_base' => 'Start'])->assertJsonPath('data.note', 'Web text');
    }

    public function test_without_the_field_the_last_text_wins_as_before(): void
    {
        $this->save(['note' => 'One']);
        $this->save(['note' => 'Two'])->assertJsonPath('data.note', 'Two');
    }

    public function test_a_combination_that_does_not_fit_is_refused_and_keeps_the_stored_note(): void
    {
        $long = str_repeat('a', 25000);
        $this->save(['note' => 'x']);
        LessonWorkspaceState::sole()->update(['note' => $long]);

        $this->save(['note' => str_repeat('b', 9000), 'note_base' => 'x'])->assertUnprocessable();
        $this->assertSame($long, LessonWorkspaceState::sole()->note);
    }

    private function save(array $data)
    {
        return $this->patchJson($this->url, $data);
    }
}
