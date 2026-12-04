<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAlertRecipientsTest extends TestCase
{
    use RefreshDatabase;

    public function test_alert_recipients_follow_role_permissions_including_explicit_super_admins(): void
    {
        $implicitSuper = User::factory()->create(['role' => 'admin', 'admin_role' => null]);
        $explicitSuper = User::factory()->create(['role' => 'admin', 'admin_role' => 'super_admin']);
        $financeManager = User::factory()->create(['role' => 'admin', 'admin_role' => 'finance_manager']);
        $financeReviewer = User::factory()->create(['role' => 'admin', 'admin_role' => 'finance_reviewer']);
        $support = User::factory()->create(['role' => 'admin', 'admin_role' => 'support_agent']);
        User::factory()->create(['role' => 'admin', 'admin_role' => 'content_editor']);
        User::factory()->create(['role' => 'student']);

        $ids = fn (string $permission) => User::adminsWithPermission($permission)->pluck('id')->sort()->values()->all();

        // Payment evidence must reach whoever can review it, including the production super admin.
        $this->assertSame(collect([$implicitSuper, $explicitSuper, $financeManager, $financeReviewer])->pluck('id')->sort()->values()->all(), $ids('payments.review'));
        $this->assertSame(collect([$implicitSuper, $explicitSuper, $financeManager])->pluck('id')->sort()->values()->all(), $ids('reconciliation.manage'));
        $this->assertSame(collect([$implicitSuper, $explicitSuper, $support])->pluck('id')->sort()->values()->all(), $ids('users.manage'));
    }

    public function test_new_support_ticket_notifies_an_explicit_super_admin(): void
    {
        $super = User::factory()->create(['role' => 'admin', 'admin_role' => 'super_admin']);
        $editor = User::factory()->create(['role' => 'admin', 'admin_role' => 'content_editor']);
        Sanctum::actingAs(User::factory()->create(['role' => 'student']));

        $this->postJson('/api/support/tickets', [
            'subject' => 'Cannot open my lesson', 'category' => 'technical', 'priority' => 'normal',
            'message' => 'The lesson page stays blank after loading.',
        ])->assertCreated();

        $this->assertDatabaseHas('user_notifications', ['user_id' => $super->id, 'type' => 'support_ticket']);
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $editor->id, 'type' => 'support_ticket']);
    }
}
