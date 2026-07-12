<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_suspending_a_user_writes_an_admin_audit_log_the_admin_can_list(): void
    {
        $this->seed(RbacSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $target = User::factory()->create();
        $target->assignRole('player');

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/admin/users/{$target->id}/suspend", [
            'duration' => 'permanent',
            'reason' => 'Repeated violations.',
        ])->assertOk();

        // The mutation wrote an audit entry attributed to the acting admin.
        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $admin->id,
            'actor_role' => 'admin',
            'action' => 'user.suspend',
            'subject_type' => $target->getMorphClass(),
            'subject_id' => $target->id,
        ]);

        // System log lists it.
        $this->getJson('/api/v1/admin/audit-logs')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'user.suspend')
            ->assertJsonPath('data.0.actor_user_id', $admin->id)
            ->assertJsonPath('data.0.is_admin_action', true)
            ->assertJsonPath('data.0.subject_id', $target->id);

        // Admin-scope lens also includes it (actor holds an admin role).
        $this->getJson('/api/v1/admin/audit-logs?scope=admin')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'user.suspend');
    }

    public function test_non_admin_cannot_view_audit_logs(): void
    {
        $this->seed(RbacSeeder::class);

        AuditLog::query()->create([
            'actor_user_id' => null,
            'actor_role' => null,
            'action' => 'user.suspend',
        ]);

        $player = User::factory()->create();
        $player->assignRole('player');
        Sanctum::actingAs($player);

        $this->getJson('/api/v1/admin/audit-logs')->assertForbidden();
    }
}
