<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildAccountUpgrade;
use App\Models\ChildProfile;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PRD-09 destructive management: remove-parent (revoke only the parent role, blocked while
 * children remain), remove-child (hard delete), migrate-child (admin-initiated upgrade claim).
 */
class AdminParentManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('admin');

        return $admin;
    }

    private function childFor(User $parent, string $birthday): ChildProfile
    {
        return ChildProfile::query()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => 'kid_'.$parent->id,
            'first_name' => 'Kid',
            'last_name' => 'One',
            'gender' => 'do_not_specify',
            'birthday' => $birthday,
        ]);
    }

    public function test_remove_parent_reverts_a_parent_only_account_to_player(): void
    {
        $parent = User::factory()->create();
        $parent->assignRole('parent');

        Sanctum::actingAs($this->admin());
        $this->deleteJson("/api/v1/admin/parents/{$parent->id}")->assertOk();

        $parent->refresh();
        $this->assertFalse($parent->hasRole('parent'));
        $this->assertTrue($parent->hasRole('player'));
    }

    public function test_remove_parent_keeps_a_pre_existing_organizer_role(): void
    {
        $parent = User::factory()->create();
        $parent->assignRole('organizer');
        $parent->assignRole('parent');

        Sanctum::actingAs($this->admin());
        $this->deleteJson("/api/v1/admin/parents/{$parent->id}")
            ->assertOk()
            ->assertJsonPath('data.roles', ['organizer']);

        $parent->refresh();
        $this->assertFalse($parent->hasRole('parent'));
        $this->assertTrue($parent->hasRole('organizer'));
        $this->assertFalse($parent->hasRole('player'));
    }

    public function test_remove_parent_is_blocked_while_non_graduated_children_remain(): void
    {
        $parent = User::factory()->create();
        $parent->assignRole('parent');
        $this->childFor($parent, '2015-01-01');

        Sanctum::actingAs($this->admin());
        $this->deleteJson("/api/v1/admin/parents/{$parent->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent']);

        $parent->refresh();
        $this->assertTrue($parent->hasRole('parent'));
    }

    public function test_admin_can_hard_delete_a_child_profile(): void
    {
        $parent = User::factory()->create();
        $parent->assignRole('parent');
        $child = $this->childFor($parent, '2015-01-01');

        Sanctum::actingAs($this->admin());
        $this->deleteJson("/api/v1/admin/children/{$child->id}")->assertNoContent();

        $this->assertDatabaseMissing('child_profiles', ['id' => $child->id]);
    }

    public function test_admin_can_migrate_an_eligible_child_via_claim_link(): void
    {
        Notification::fake();

        $parent = User::factory()->create();
        $parent->assignRole('parent');
        $child = $this->childFor($parent, '2000-01-01'); // 18+

        Sanctum::actingAs($this->admin());
        $this->postJson("/api/v1/admin/children/{$child->id}/migrate", [
            'email' => 'grown.kid@example.com',
        ])->assertCreated();

        $this->assertDatabaseHas('child_account_upgrades', [
            'child_profile_id' => $child->id,
            'parent_user_id' => $parent->id,
            'email' => 'grown.kid@example.com',
            'status' => ChildAccountUpgrade::STATUS_PENDING,
        ]);
    }

    public function test_migrate_rejects_an_underage_child(): void
    {
        $parent = User::factory()->create();
        $parent->assignRole('parent');
        $child = $this->childFor($parent, '2015-01-01'); // under 18

        Sanctum::actingAs($this->admin());
        $this->postJson("/api/v1/admin/children/{$child->id}/migrate", [
            'email' => 'too.young@example.com',
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('child_account_upgrades', ['child_profile_id' => $child->id]);
    }

    public function test_non_admin_cannot_manage_parents_or_children(): void
    {
        $player = User::factory()->create();
        $player->assignRole('player');
        $parent = User::factory()->create();
        $parent->assignRole('parent');
        $child = $this->childFor($parent, '2015-01-01');

        Sanctum::actingAs($player);
        $this->deleteJson("/api/v1/admin/parents/{$parent->id}")->assertForbidden();
        $this->deleteJson("/api/v1/admin/children/{$child->id}")->assertForbidden();
        $this->postJson("/api/v1/admin/children/{$child->id}/migrate", ['email' => 'x@example.com'])
            ->assertForbidden();
    }
}
