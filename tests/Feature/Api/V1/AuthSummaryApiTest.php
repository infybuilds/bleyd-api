<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildProfile;
use App\Models\PlayerProfile;
use App\Models\RankingBoard;
use App\Models\RankingScore;
use App\Models\RankingType;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthSummaryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_auth_summary_returns_guest_payload_without_authentication(): void
    {
        $this->getJson('/api/v1/auth/summary')
            ->assertOk()
            ->assertJsonPath('authenticated', false)
            ->assertJsonPath('account', null)
            ->assertJsonPath('active_profile', null)
            ->assertJsonPath('profiles', [])
            ->assertJsonPath('user', null);
    }

    public function test_auth_summary_returns_lightweight_authenticated_payload_for_account_profile(): void
    {
        Role::findOrCreate('player', 'sanctum');
        Role::findOrCreate('parent', 'sanctum');

        $user = User::factory()->create([
            'blader_name' => 'summary-parent',
        ]);
        $user->assignRole(['player', 'parent']);

        $profile = app(PlayerProfileSyncService::class)->ensureAccountProfileFor($user);
        $this->createActiveGlobalRankingScore($profile, 1337);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/summary');

        $response
            ->assertOk()
            ->assertJsonPath('authenticated', true)
            ->assertJsonPath('account.id', $user->id)
            ->assertJsonPath('active_profile.id', $profile->id)
            ->assertJsonPath('active_profile.kind', 'account')
            ->assertJsonPath('profiles.0.id', $profile->id)
            ->assertJsonPath('user.id', $profile->id)
            ->assertJsonPath('user.active_profile_kind', 'account')
            ->assertJsonPath('user.capabilities.can_access_member_surface', true)
            ->assertJsonPath('user.capabilities.is_parent', true)
            ->assertJsonPath('user.capabilities.can_view_children', true)
            ->assertJsonMissingPath('user.address')
            ->assertJsonMissingPath('active_profile.address');

        $this->assertEqualsCanonicalizing(['player', 'parent'], $response->json('user.roles', []));
        $this->assertSame(1337.0, (float) $response->json('user.ranking_points'));
    }

    public function test_auth_summary_honors_active_player_profile_header_for_child_profile(): void
    {
        Role::findOrCreate('player', 'sanctum');
        Role::findOrCreate('parent', 'sanctum');

        $parent = User::factory()->create([
            'blader_name' => 'summary-parent',
        ]);
        $parent->assignRole(['player', 'parent']);

        app(PlayerProfileSyncService::class)->ensureAccountProfileFor($parent);

        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => 'summary-child',
        ]);
        $childPlayerProfile = app(PlayerProfileSyncService::class)->syncChildProfile($childProfile);

        $this->createActiveGlobalRankingScore($childPlayerProfile, 420);

        Sanctum::actingAs($parent);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $childPlayerProfile->id)
            ->getJson('/api/v1/auth/summary');

        $response
            ->assertOk()
            ->assertJsonPath('authenticated', true)
            ->assertJsonPath('active_profile.id', $childPlayerProfile->id)
            ->assertJsonPath('active_profile.kind', 'child')
            ->assertJsonPath('active_profile.blader_name', 'summary-child')
            ->assertJsonPath('profiles.0.id', $childPlayerProfile->id)
            ->assertJsonPath('user.id', $childPlayerProfile->id)
            ->assertJsonPath('user.active_profile_kind', 'child')
            ->assertJsonPath('user.capabilities.can_access_member_surface', true)
            ->assertJsonPath('user.capabilities.can_access_admin_panel', false)
            ->assertJsonPath('user.capabilities.can_view_children', false);

        $this->assertSame(['player'], $response->json('user.roles', []));
        $this->assertSame(420.0, (float) $response->json('user.ranking_points'));
    }

    private function createActiveGlobalRankingScore(PlayerProfile $profile, int|float $points): void
    {
        $type = RankingType::query()->create([
            'code' => 'battle',
            'name' => 'Battle',
            'source_domain' => 'battle',
            'is_active' => true,
        ]);

        $board = RankingBoard::query()->create([
            'ruleset_id' => $type->id,
            'scope_level' => 'global',
            'is_active' => true,
        ]);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'player_profile_id' => $profile->id,
            'user_id' => $profile->owner_user_id,
            'points' => $points,
            'rank_position' => 1,
        ]);
    }
}
