<?php

namespace Tests\Feature;

use App\Models\ApplicationIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientErrorTest extends TestCase
{
    use RefreshDatabase;

    private function report(array $overrides = [])
    {
        return $this->postJson('/api/client-errors', $overrides + [
            'platform' => 'android',
            'app_version' => '1.0.0+1',
            'error' => 'StateError: Bad state: No element for id 42',
            'stack' => "#0 List.first\n#1 LessonScreen.build\n#2 StatelessElement.build\n#3 other",
        ]);
    }

    public function test_reports_are_grouped_into_one_incident(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'student']));

        $this->report()->assertStatus(202);
        $this->report(['error' => 'StateError: Bad state: No element for id 7'])->assertStatus(202);

        $incident = ApplicationIncident::sole();
        $this->assertSame('mobile_error', $incident->type);
        $this->assertSame('error', $incident->severity);
        $this->assertSame(2, $incident->occurrences);
        $this->assertSame('Mobile: StateError', $incident->title);
    }

    public function test_fatal_reports_are_critical_and_input_is_validated(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'student']));

        $this->report(['fatal' => true])->assertStatus(202);
        $this->assertSame('critical', ApplicationIncident::sole()->severity);
        $this->report(['platform' => 'windows'])->assertUnprocessable();
        $this->report(['error' => str_repeat('x', 301)])->assertUnprocessable();
    }

    public function test_guests_cannot_report(): void
    {
        $this->report()->assertUnauthorized();
        $this->assertSame(0, ApplicationIncident::count());
    }
}
