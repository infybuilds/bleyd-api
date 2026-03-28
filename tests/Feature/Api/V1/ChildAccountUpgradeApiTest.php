<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildAccountUpgrade;
use App\Models\ChildProfile;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Notifications\ChildAccountUpgradeClaimNotification;
use App\Services\Auth\PlayerProfileSyncService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChildAccountUpgradeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_parent_can_initiate_account_upgrade_for_an_eligible_child_profile(): void
    {
        $this->seed(RbacSeeder::class);
        Notification::fake();

        $parent = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        $parent->assignRole(['player', 'parent']);

        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => 'adult-child-player',
            'birthday' => now()->subYears(18)->toDateString(),
        ]);

        app(PlayerProfileSyncService::class)->syncChildProfile($childProfile);
        Sanctum::actingAs($parent);

        $this->postJson("/api/v1/parent/children/{$childProfile->id}/upgrade-account", [
            'email' => 'adult.child@example.com',
        ])->assertCreated()
            ->assertJsonPath('message', 'Upgrade claim link sent.')
            ->assertJsonPath('data.status', ChildAccountUpgrade::STATUS_PENDING)
            ->assertJsonPath('data.child_profile.id', $childProfile->id)
            ->assertJsonPath('data.child_profile.blader_name', 'adult-child-player')
            ->assertJsonPath('data.email_hint', 'a***@example.com');

        $this->assertDatabaseHas('child_account_upgrades', [
            'child_profile_id' => $childProfile->id,
            'parent_user_id' => $parent->id,
            'email' => 'adult.child@example.com',
            'status' => ChildAccountUpgrade::STATUS_PENDING,
        ]);

        Notification::assertSentOnDemand(
            ChildAccountUpgradeClaimNotification::class,
            function (object $notification, array $channels, object $notifiable): bool {
                return in_array('mail', $channels, true)
                    && method_exists($notifiable, 'routeNotificationFor')
                    && $notifiable->routeNotificationFor('mail', $notification) === 'adult.child@example.com';
            },
        );
    }

    public function test_parent_cannot_initiate_account_upgrade_for_an_underage_child_profile(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        $parent->assignRole(['player', 'parent']);

        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
            'birthday' => now()->subYears(17)->toDateString(),
        ]);

        app(PlayerProfileSyncService::class)->syncChildProfile($childProfile);
        Sanctum::actingAs($parent);

        $this->postJson("/api/v1/parent/children/{$childProfile->id}/upgrade-account", [
            'email' => 'future-adult@example.com',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['child']);
    }

    public function test_parent_cannot_delete_child_profile_while_a_pending_upgrade_claim_exists(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        $parent->assignRole(['player', 'parent']);

        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
            'birthday' => now()->subYears(18)->toDateString(),
        ]);

        app(PlayerProfileSyncService::class)->syncChildProfile($childProfile);

        ChildAccountUpgrade::query()->create([
            'child_profile_id' => $childProfile->id,
            'parent_user_id' => $parent->id,
            'email' => 'adult@example.com',
            'token_hash' => hash('sha256', 'pending-claim-token'),
            'status' => ChildAccountUpgrade::STATUS_PENDING,
            'expires_at' => now()->addDay(),
        ]);

        Sanctum::actingAs($parent);

        $this->deleteJson("/api/v1/parent/children/{$childProfile->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['child']);

        $this->assertDatabaseHas('child_profiles', [
            'id' => $childProfile->id,
        ]);
    }

    public function test_claim_link_can_be_completed_while_preserving_the_existing_player_profile_id(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        $parent->assignRole(['player', 'parent']);

        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => 'graduating-child',
            'birthday' => now()->subYears(18)->toDateString(),
        ]);

        $playerProfile = app(PlayerProfileSyncService::class)->syncChildProfile($childProfile);
        $token = 'complete-upgrade-token';

        ChildAccountUpgrade::query()->create([
            'child_profile_id' => $childProfile->id,
            'parent_user_id' => $parent->id,
            'email' => 'grownup@example.com',
            'token_hash' => hash('sha256', $token),
            'status' => ChildAccountUpgrade::STATUS_PENDING,
            'expires_at' => now()->addDay(),
        ]);

        $this->postJson("/api/v1/auth/child-account-upgrades/{$token}/complete", [
            'password' => 'new-password123',
            'password_confirmation' => 'new-password123',
        ])->assertOk()
            ->assertJsonPath('message', 'Account upgrade completed. You can now sign in.')
            ->assertJsonPath('data.status', ChildAccountUpgrade::STATUS_COMPLETED)
            ->assertJsonPath('data.child_profile.id', $childProfile->id);

        $upgradedUser = User::query()->where('email', 'grownup@example.com')->firstOrFail();
        $this->assertNotNull($upgradedUser->email_verified_at);
        $this->assertTrue($upgradedUser->hasRole('player'));
        $this->assertSame(
            $playerProfile->id,
            PlayerProfile::query()->where('user_id', $upgradedUser->id)->value('id'),
        );

        $this->assertDatabaseHas('child_profiles', [
            'id' => $childProfile->id,
            'graduated_to_user_id' => $upgradedUser->id,
        ]);
        $this->assertDatabaseHas('player_profiles', [
            'id' => $playerProfile->id,
            'owner_user_id' => $upgradedUser->id,
            'user_id' => $upgradedUser->id,
            'child_profile_id' => null,
            'kind' => 'account',
            'blader_name' => 'graduating-child',
        ]);
        $this->assertDatabaseMissing('player_profiles', [
            'child_profile_id' => $childProfile->id,
        ]);

        Sanctum::actingAs($parent);
        $this->getJson('/api/v1/parent/children')
            ->assertOk()
            ->assertJsonPath('meta.count', 0);
    }

    public function test_expired_claim_link_is_rejected_and_marked_expired(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        $parent->assignRole(['player', 'parent']);

        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
            'birthday' => now()->subYears(18)->toDateString(),
        ]);

        $token = 'expired-upgrade-token';
        $upgrade = ChildAccountUpgrade::query()->create([
            'child_profile_id' => $childProfile->id,
            'parent_user_id' => $parent->id,
            'email' => 'expired@example.com',
            'token_hash' => hash('sha256', $token),
            'status' => ChildAccountUpgrade::STATUS_PENDING,
            'expires_at' => now()->subMinute(),
        ]);

        $this->getJson("/api/v1/auth/child-account-upgrades/{$token}")
            ->assertStatus(410)
            ->assertJsonPath('message', 'This child account upgrade link has expired.');

        $this->assertSame(
            ChildAccountUpgrade::STATUS_EXPIRED,
            $upgrade->fresh()->status,
        );
    }
}
