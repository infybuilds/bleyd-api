<?php

namespace Tests\Feature\Admin;

use App\Models\RankingBoard;
use App\Models\RankingScore;
use App\Models\RankingType;
use App\Models\OrganizerGrant;
use App\Models\TournamentRequest;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_overview_requires_admin_role(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);
        $this->getJson('/api/v1/admin/overview')->assertForbidden();
        $this->getJson('/api/v1/admin/organizer-grants')->assertForbidden();

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'users_total',
                    'tournaments_total',
                    'organizer_requests_pending',
                    'organizer_grants_active',
                ],
            ]);
        $this->getJson('/api/v1/admin/organizer-grants')
            ->assertOk()
            ->assertJsonStructure([
                'data',
                'links',
                'meta',
            ]);
    }

    public function test_organizer_request_admin_endpoints_require_admin_role(): void
    {
        $this->seed(RbacSeeder::class);

        $requester = User::factory()->create();
        $requester->assignRole('player');

        $request = TournamentRequest::query()->create([
            'requester_user_id' => (int) $requester->id,
            'status' => 'for_verification',
            'expires_on' => null,
        ]);

        $nonAdmin = User::factory()->create();
        $nonAdmin->assignRole('player');
        Sanctum::actingAs($nonAdmin);

        $this->getJson('/api/v1/organizer-requests')->assertForbidden();
        $this->patchJson("/api/v1/organizer-requests/{$request->id}", [
            'status' => 'approved',
        ])->assertForbidden();

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/organizer-requests')->assertOk();
        $this->patchJson("/api/v1/organizer-requests/{$request->id}", [
            'status' => 'declined',
        ])->assertOk();
    }

    public function test_approving_organizer_request_starts_quota_at_five_free_creations(): void
    {
        $this->seed(RbacSeeder::class);

        $requester = User::factory()->create();
        $requester->assignRole('player');

        $request = TournamentRequest::query()->create([
            'requester_user_id' => (int) $requester->id,
            'status' => 'for_verification',
            'expires_on' => null,
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/organizer-requests/{$request->id}", [
            'status' => 'approved',
        ])->assertOk();

        $grant = OrganizerGrant::query()->where('user_id', $requester->id)->firstOrFail();

        $this->assertSame(5, (int) $grant->free_tournament_creations_remaining);
        $this->assertTrue($requester->fresh()->hasRole('organizer'));
    }

    public function test_admin_can_apply_temporary_restriction_and_lift_it(): void
    {
        $this->seed(RbacSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $player = User::factory()->create();
        $player->assignRole('player');

        $frozenNow = CarbonImmutable::parse('2026-04-06 10:00:00');
        $this->travelTo($frozenNow);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/admin/users/{$player->id}/suspend", [
            'duration' => '1_week',
            'reason' => 'Repeated match report abuse',
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $player->id)
            ->assertJsonPath('data.is_suspended', true)
            ->assertJsonPath('data.suspension_reason', 'Repeated match report abuse');

        $player->refresh();

        $this->assertTrue($player->isSuspended());
        $this->assertTrue($player->suspended_at?->equalTo($frozenNow));
        $this->assertTrue($player->suspension_ends_at?->equalTo($frozenNow->addWeek()));

        $this->postJson("/api/v1/admin/users/{$player->id}/unsuspend")
            ->assertOk()
            ->assertJsonPath('data.id', $player->id)
            ->assertJsonPath('data.is_suspended', false)
            ->assertJsonPath('data.suspended_at', null)
            ->assertJsonPath('data.suspension_ends_at', null);

        $player->refresh();

        $this->assertFalse($player->isSuspended());
        $this->assertNull($player->suspended_at);
        $this->assertNull($player->suspension_ends_at);
        $this->assertNull($player->suspension_reason);
    }

    public function test_expired_temporary_restriction_no_longer_blocks_protected_requests(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create([
            'suspended_at' => now()->subWeek(),
            'suspension_ends_at' => now()->subDay(),
            'suspension_reason' => 'Timeout penalty',
        ]);
        $player->assignRole('player');

        Sanctum::actingAs($player);

        $this->getJson('/api/v1/auth/profile')->assertOk();
    }

    public function test_admin_player_scores_endpoint_returns_user_restriction_metadata_without_leaking_it_publicly(): void
    {
        $this->seed(RbacSeeder::class);

        $type = RankingType::query()->create([
            'code' => 'duel_ranking',
            'name' => 'Duel Ranking',
            'source_domain' => 'battle',
            'is_active' => true,
        ]);

        $board = RankingBoard::query()->create([
            'ruleset_id' => $type->id,
            'scope_level' => 'global',
            'is_active' => true,
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $player = User::factory()->create([
            'suspended_at' => now(),
            'suspension_ends_at' => now()->addDay(),
            'suspension_reason' => 'Unsportsmanlike conduct',
        ]);
        $player->assignRole('player');

        $playerProfileId = $this->ensureAccountProfileId($player);

        $score = RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $player->id,
            'player_profile_id' => $playerProfileId,
            'points' => 120.5,
            'wins' => 12,
            'losses' => 1,
            'draws' => 0,
            'matches_played' => 13,
            'rank_position' => 1,
        ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/admin/rankings/boards/{$board->id}/scores?per_page=10")
            ->assertOk()
            ->assertJsonPath('data.0.id', $score->id)
            ->assertJsonPath('data.0.user_id', $player->id)
            ->assertJsonPath('data.0.player_profile_id', $playerProfileId)
            ->assertJsonPath('data.0.user.id', $player->id)
            ->assertJsonPath('data.0.user.is_suspended', true)
            ->assertJsonPath('data.0.user.suspension_reason', 'Unsportsmanlike conduct');

        $publicPayload = $this->getJson("/api/v1/rankings/boards/{$board->id}/scores?per_page=10")
            ->assertOk()
            ->json();

        $this->assertArrayNotHasKey('is_suspended', $publicPayload['data'][0]['user']);
        $this->assertArrayNotHasKey('suspension_reason', $publicPayload['data'][0]['user']);
    }

    private function ensureAccountProfileId(User $user): int
    {
        return (int) app(PlayerProfileSyncService::class)
            ->ensureAccountProfileFor($user)
            ->id;
    }
}
