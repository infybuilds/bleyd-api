<?php

namespace Tests\Feature\Api\V1;

use App\Models\OrganizerGrant;
use App\Models\User;
use App\Services\Auth\UserCapabilitiesService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminOrganizerGrantManagementTest extends TestCase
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

    /**
     * @return array{0: User, 1: OrganizerGrant}
     */
    private function organizer(string $status = OrganizerGrant::STATUS_ACTIVE, ?string $validUntil = null): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('organizer');

        $grant = OrganizerGrant::query()->create([
            'user_id' => $user->id,
            'status' => $status,
            'valid_until' => $validUntil ?? now()->addDays(30)->toDateString(),
            'last_renewed_at' => now(),
            'free_tournament_creations_remaining' => 2,
        ]);

        return [$user, $grant];
    }

    public function test_admin_can_revoke_a_grant_and_role_is_removed(): void
    {
        [$organizer, $grant] = $this->organizer();

        Sanctum::actingAs($this->admin());
        $response = $this->postJson("/api/v1/admin/organizer-grants/{$grant->id}/revoke");

        $response->assertOk()->assertJsonPath('data.status', OrganizerGrant::STATUS_REVOKED);
        $this->assertFalse($organizer->fresh()->hasRole('organizer'));
    }

    public function test_admin_can_reactivate_a_revoked_grant(): void
    {
        [$organizer, $grant] = $this->organizer(status: OrganizerGrant::STATUS_REVOKED);
        $organizer->removeRole('organizer');

        Sanctum::actingAs($this->admin());
        $response = $this->postJson("/api/v1/admin/organizer-grants/{$grant->id}/reactivate", [
            'valid_until' => now()->addDays(365)->toDateString(),
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', OrganizerGrant::STATUS_ACTIVE)
            ->assertJsonPath('data.is_active_now', true);
        $this->assertTrue($organizer->fresh()->hasRole('organizer'));
    }

    public function test_admin_can_adjust_valid_until_and_free_creations(): void
    {
        [, $grant] = $this->organizer();
        $newDate = now()->addDays(90)->toDateString();

        Sanctum::actingAs($this->admin());
        $response = $this->patchJson("/api/v1/admin/organizer-grants/{$grant->id}", [
            'valid_until' => $newDate,
            'free_tournament_creations_remaining' => 10,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.free_tournament_creations_remaining', 10);
        $this->assertDatabaseHas('organizer_grants', [
            'id' => $grant->id,
            'free_tournament_creations_remaining' => 10,
        ]);
        $this->assertSame($newDate, $grant->fresh()->valid_until?->toDateString());
    }

    public function test_non_admin_cannot_manage_grants(): void
    {
        [$organizer, $grant] = $this->organizer();

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/admin/organizer-grants/{$grant->id}/revoke")->assertForbidden();
    }

    public function test_revoked_organizer_cannot_self_reapply(): void
    {
        [$organizer, $grant] = $this->organizer();

        Sanctum::actingAs($this->admin());
        $this->postJson("/api/v1/admin/organizer-grants/{$grant->id}/revoke")->assertOk();

        $this->assertFalse(
            app(UserCapabilitiesService::class)->isOrganizerRequestRoleEligible($organizer->fresh())
        );
    }
}
