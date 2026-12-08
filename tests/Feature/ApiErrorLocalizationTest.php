<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class ApiErrorLocalizationTest extends TestCase
{
    use RefreshDatabase;

    private function partialPlacement(string $language)
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'student']));
        $this->putJson('/api/student/onboarding/preferences', [
            'grade' => 'grade-1', 'semester' => 'semester-1', 'learning_goal' => 'projects',
            'experience_level' => 'none', 'weekly_goal_minutes' => 120,
        ])->assertOk();

        return $this->withHeader('Accept-Language', $language)
            ->postJson('/api/student/onboarding/placement', ['answers' => ['variables' => 'a']]);
    }

    public function test_business_denials_follow_the_requested_language(): void
    {
        $this->partialPlacement('ar')->assertStatus(422)
            ->assertExactJson(['message' => 'أجب عن كل أسئلة تحديد المستوى.']);
        $this->partialPlacement('en')->assertStatus(422)
            ->assertJsonPath('message', 'Answer every placement question.');
    }

    public function test_untranslated_messages_keep_the_default_response(): void
    {
        $this->withHeader('Accept-Language', 'ar')->getJson('/api/courses/does-not-exist')
            ->assertNotFound()->assertJsonStructure(['message']);
    }

    /** New English API denials must ship with an Arabic translation. */
    public function test_every_english_api_message_has_an_arabic_translation(): void
    {
        $arabic = json_decode(file_get_contents(lang_path('ar.json')), true);
        $missing = [];
        $files = Finder::create()->files()->name('*.php')->in(app_path())->notPath('Http/Controllers/Web');
        foreach ($files as $file) {
            $source = $file->getContents();
            preg_match_all("/abort(?:_if|_unless)?\\((?:[^;]*?),\\s*\\d{3},\\s*'((?:[^'\\\\]|\\\\.)+)'/", $source, $aborts);
            preg_match_all("/ValidationException::withMessages\\(\\[[^\\]]*?=>\\s*\\[?'((?:[^'\\\\]|\\\\.)+)'/", $source, $validation);
            foreach ([...$aborts[1], ...$validation[1]] as $message) {
                $message = str_replace("\\'", "'", $message);
                if (preg_match('/[A-Za-z]/', $message) && ! preg_match('/\p{Arabic}/u', $message) && ! isset($arabic[$message])) {
                    $missing[] = $file->getRelativePathname().': '.$message;
                }
            }
        }
        $this->assertSame([], $missing);
    }
}
