<?php

namespace Tests\Feature\Api\V1;

use App\Models\PlayerProfile;
use App\Models\RankingBoard;
use App\Models\RankingHistory;
use App\Models\RankingScore;
use App\Models\RankingType;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RankingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_list_ranking_types_and_boards_with_filters(): void
    {
        $activeType = RankingType::query()->create([
            'code' => 'duel_ranking',
            'name' => 'Duel Ranking',
            'source_domain' => 'battle',
            'is_active' => true,
        ]);

        $inactiveType = RankingType::query()->create([
            'code' => 'tournament_ranking',
            'name' => 'Tournament Ranking',
            'source_domain' => 'tournament',
            'is_active' => false,
        ]);

        $activeBoard = RankingBoard::query()->create([
            'ruleset_id' => $activeType->id,
            'scope_level' => 'global',
            'is_active' => true,
        ]);

        RankingBoard::query()->create([
            'ruleset_id' => $inactiveType->id,
            'scope_level' => 'global',
            'is_active' => false,
        ]);

        $this->getJson('/api/v1/rankings/types?is_active=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $activeType->id);

        $this->getJson("/api/v1/rankings/boards?ruleset_id={$activeType->id}&is_active=1")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $activeBoard->id)
            ->assertJsonPath('data.0.ruleset.id', $activeType->id);
    }

    public function test_can_show_ranking_board_scores_and_history(): void
    {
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

        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $userAProfileId = $this->ensureAccountProfileId($userA);
        $userBProfileId = $this->ensureAccountProfileId($userB);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $userA->id,
            'player_profile_id' => $userAProfileId,
            'points' => 120.5,
            'wins' => 12,
            'losses' => 1,
            'draws' => 0,
            'matches_played' => 13,
            'rank_position' => 1,
        ]);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $userB->id,
            'player_profile_id' => $userBProfileId,
            'points' => 75.25,
            'wins' => 7,
            'losses' => 4,
            'draws' => 1,
            'matches_played' => 12,
            'rank_position' => 2,
        ]);

        RankingHistory::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $userA->id,
            'player_profile_id' => $userAProfileId,
            'source_type' => 'manual_adjustment',
            'source_id' => 1001,
            'points_delta' => 20.5,
            'occurred_at' => now()->subHour(),
            'note' => 'Bootstrap adjustment',
        ]);

        RankingHistory::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $userB->id,
            'player_profile_id' => $userBProfileId,
            'source_type' => 'battle',
            'source_id' => 1002,
            'points_delta' => 5,
            'occurred_at' => now(),
            'note' => 'Battle result',
        ]);

        $this->getJson("/api/v1/rankings/boards/{$board->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $board->id)
            ->assertJsonPath('data.ruleset.id', $type->id);

        $this->getJson("/api/v1/rankings/boards/{$board->id}/scores?sort_by=points&sort_dir=desc")
            ->assertOk()
            ->assertJsonPath('data.0.user_id', $userAProfileId)
            ->assertJsonPath('data.0.rank_position', 1)
            ->assertJsonPath('data.0.user.profile_image_url', null);

        $this->getJson("/api/v1/rankings/boards/{$board->id}/history?source_type=manual_adjustment")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.source_type', 'manual_adjustment');
    }

    public function test_include_unranked_scores_can_render_new_players_with_zero_stats(): void
    {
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

        $scoredUser = User::factory()->create();
        $newPlayer = User::factory()->create();
        $admin = User::factory()->create();
        $scoredUserProfileId = $this->ensureAccountProfileId($scoredUser);
        $newPlayerProfileId = $this->ensureAccountProfileId($newPlayer);
        $adminProfileId = $this->ensureAccountProfileId($admin);

        Role::findOrCreate('admin', 'sanctum');
        $admin->assignRole('admin');

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $scoredUser->id,
            'player_profile_id' => $scoredUserProfileId,
            'points' => 15,
            'wins' => 2,
            'losses' => 0,
            'draws' => 0,
            'matches_played' => 2,
            'rank_position' => 1,
        ]);

        $response = $this->getJson(
            "/api/v1/rankings/boards/{$board->id}/scores?sort_by=points&sort_dir=desc&include_unranked=1&per_page=100"
        );

        $response->assertOk();
        $items = collect($response->json('data'));

        $this->assertTrue($items->contains(fn (array $entry): bool => (int) $entry['user_id'] === $scoredUserProfileId));
        $this->assertTrue($items->contains(fn (array $entry): bool => (int) $entry['user_id'] === $newPlayerProfileId));
        $this->assertFalse($items->contains(fn (array $entry): bool => (int) $entry['user_id'] === $adminProfileId));

        $newPlayerEntry = $items->first(fn (array $entry): bool => (int) $entry['user_id'] === $newPlayerProfileId);
        $this->assertNotNull($newPlayerEntry);
        $this->assertSame(0, (int) ($newPlayerEntry['matches_played'] ?? -1));
        $this->assertSame(0, (int) ($newPlayerEntry['wins'] ?? -1));
        $this->assertSame(0, (int) ($newPlayerEntry['losses'] ?? -1));
        $this->assertSame(0, (int) ($newPlayerEntry['draws'] ?? -1));

        $this->assertDatabaseHas('ranking_scores', [
            'leaderboard_id' => $board->id,
            'player_profile_id' => $newPlayerProfileId,
            'matches_played' => 0,
            'wins' => 0,
            'losses' => 0,
            'draws' => 0,
        ]);
    }

    public function test_admin_and_moderator_scores_are_filtered_from_ranking_results(): void
    {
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

        Role::findOrCreate('admin', 'sanctum');
        Role::findOrCreate('moderator', 'sanctum');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $adminProfileId = $this->ensureAccountProfileId($admin);

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');
        $moderatorProfileId = $this->ensureAccountProfileId($moderator);

        $player = User::factory()->create();
        $playerProfileId = $this->ensureAccountProfileId($player);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $admin->id,
            'player_profile_id' => $adminProfileId,
            'points' => 999,
            'wins' => 40,
            'losses' => 1,
            'draws' => 0,
            'matches_played' => 41,
            'rank_position' => 1,
        ]);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $moderator->id,
            'player_profile_id' => $moderatorProfileId,
            'points' => 888,
            'wins' => 35,
            'losses' => 2,
            'draws' => 0,
            'matches_played' => 37,
            'rank_position' => 2,
        ]);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $player->id,
            'player_profile_id' => $playerProfileId,
            'points' => 120,
            'wins' => 12,
            'losses' => 3,
            'draws' => 0,
            'matches_played' => 15,
            'rank_position' => 3,
        ]);

        $response = $this->getJson(
            "/api/v1/rankings/boards/{$board->id}/scores?sort_by=points&sort_dir=desc&per_page=100"
        );

        $response->assertOk();
        $items = collect($response->json('data'));

        $this->assertTrue($items->contains(fn (array $entry): bool => (int) $entry['user_id'] === $playerProfileId));
        $this->assertFalse($items->contains(fn (array $entry): bool => (int) $entry['user_id'] === $adminProfileId));
        $this->assertFalse($items->contains(fn (array $entry): bool => (int) $entry['user_id'] === $moderatorProfileId));
    }

    public function test_ranking_cursor_pagination_and_shape_are_stable(): void
    {
        RankingType::query()->create([
            'code' => 'duel_ranking',
            'name' => 'Duel Ranking',
            'source_domain' => 'battle',
            'is_active' => true,
        ]);

        RankingType::query()->create([
            'code' => 'tournament_ranking',
            'name' => 'Tournament Ranking',
            'source_domain' => 'tournament',
            'is_active' => true,
        ]);

        $first = $this->getJson('/api/v1/rankings/types?per_page=1');
        $first->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonStructure([
                'data' => [[
                    'id',
                    'code',
                    'name',
                    'source_domain',
                    'is_active',
                    'created_at',
                    'updated_at',
                ]],
            ]);

        $payload = $first->json();
        $nextUrl = $payload['next_page_url'] ?? ($payload['links']['next'] ?? null);
        $this->assertNotNull($nextUrl);

        $second = $this->getJson($nextUrl);
        $second->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_ranking_validation_errors_are_enforced(): void
    {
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

        $this->getJson('/api/v1/rankings/types?source_domain=invalid_domain')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_domain']);

        $this->getJson("/api/v1/rankings/boards/{$board->id}/scores?sort_by=invalid_field")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sort_by']);
    }

    public function test_tied_scores_are_sorted_by_registration_date_ascending(): void
    {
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

        $userEarly = User::factory()->create();
        $userEarly->forceFill(['created_at' => now()->subDays(2)])->save();
        $userEarlyProfileId = $this->ensureAccountProfileId($userEarly);

        $userMiddle = User::factory()->create();
        $userMiddle->forceFill(['created_at' => now()->subDay()])->save();
        $userMiddleProfileId = $this->ensureAccountProfileId($userMiddle);

        $userLate = User::factory()->create();
        $userLate->forceFill(['created_at' => now()])->save();
        $userLateProfileId = $this->ensureAccountProfileId($userLate);

        foreach ([
            [$userEarly, $userEarlyProfileId],
            [$userMiddle, $userMiddleProfileId],
            [$userLate, $userLateProfileId],
        ] as [$user, $profileId]) {
            RankingScore::query()->create([
                'leaderboard_id' => $board->id,
                'user_id' => $user->id,
                'player_profile_id' => $profileId,
                'points' => 0,
                'wins' => 0,
                'losses' => 0,
                'draws' => 0,
                'matches_played' => 0,
            ]);
        }

        $response = $this->getJson(
            "/api/v1/rankings/boards/{$board->id}/scores?sort_by=points&sort_dir=desc"
        );

        $response->assertOk();

        $data = $response->json('data');
        $this->assertCount(3, $data);
        $this->assertSame($userEarlyProfileId, (int) $data[0]['user_id']);
        $this->assertSame($userMiddleProfileId, (int) $data[1]['user_id']);
        $this->assertSame($userLateProfileId, (int) $data[2]['user_id']);
    }

    public function test_ranking_scores_are_capped_to_top_100_entries(): void
    {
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

        $users = User::factory()->count(120)->create();

        foreach ($users as $index => $user) {
            RankingScore::query()->create([
                'leaderboard_id' => $board->id,
                'user_id' => $user->id,
                'player_profile_id' => $this->ensureAccountProfileId($user),
                'points' => 120 - $index,
                'wins' => 120 - $index,
                'losses' => 0,
                'draws' => 0,
                'matches_played' => 120 - $index,
                'rank_position' => $index + 1,
            ]);
        }

        $response = $this->getJson(
            "/api/v1/rankings/boards/{$board->id}/scores?sort_by=points&sort_dir=desc&per_page=100"
        );

        $response
            ->assertOk()
            ->assertJsonCount(100, 'data')
            ->assertJsonPath('data.0.rank_position', 1)
            ->assertJsonPath('data.99.rank_position', 100);

        $payload = $response->json();
        $nextUrl = $payload['next_page_url'] ?? ($payload['links']['next'] ?? null);
        $this->assertNull($nextUrl);
    }

    public function test_scores_response_includes_total_players_excluding_staff(): void
    {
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

        Role::findOrCreate('admin', 'sanctum');

        $playerOne = User::factory()->create();
        $playerTwo = User::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->ensureAccountProfileId($playerOne);
        $this->ensureAccountProfileId($playerTwo);
        $this->ensureAccountProfileId($admin);

        // Two non-staff players present, no scores yet: board renders empty but total is exposed.
        $this->getJson("/api/v1/rankings/boards/{$board->id}/scores?sort_by=points&sort_dir=desc&per_page=100")
            ->assertOk()
            ->assertJsonPath('meta.total_players', 2);
    }

    public function test_ranking_scores_can_be_filtered_by_search_term(): void
    {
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

        $match = User::factory()->create(['blader_name' => 'ZoroSearchable']);
        $other = User::factory()->create(['blader_name' => 'NamiElsewhere']);
        $matchProfileId = $this->ensureAccountProfileId($match);
        $otherProfileId = $this->ensureAccountProfileId($other);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $match->id,
            'player_profile_id' => $matchProfileId,
            'points' => 50,
            'wins' => 5,
            'losses' => 0,
            'draws' => 0,
            'matches_played' => 5,
            'rank_position' => 1,
        ]);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $other->id,
            'player_profile_id' => $otherProfileId,
            'points' => 40,
            'wins' => 4,
            'losses' => 1,
            'draws' => 0,
            'matches_played' => 5,
            'rank_position' => 2,
        ]);

        $response = $this
            ->getJson("/api/v1/rankings/boards/{$board->id}/scores?search=Zoro&per_page=100")
            ->assertOk();

        $items = collect($response->json('data'));

        $this->assertTrue(
            $items->contains(fn (array $entry): bool => (int) $entry['user_id'] === $matchProfileId)
        );
        $this->assertFalse(
            $items->contains(fn (array $entry): bool => (int) $entry['user_id'] === $otherProfileId)
        );
    }

    public function test_ranking_scores_can_be_filtered_by_city(): void
    {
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

        $region = \App\Models\Region::query()->create(['name' => 'Region L', 'country_code' => 'PH', 'is_active' => true]);
        $cityHere = \App\Models\City::query()->create(['region_id' => $region->id, 'name' => 'Here City', 'is_active' => true]);
        $cityAway = \App\Models\City::query()->create(['region_id' => $region->id, 'name' => 'Away City', 'is_active' => true]);

        $here = User::factory()->create();
        $away = User::factory()->create();
        $hereProfileId = $this->ensureAccountProfileId($here);
        $awayProfileId = $this->ensureAccountProfileId($away);

        PlayerProfile::query()->whereKey($hereProfileId)->update(['region_id' => $region->id, 'city_id' => $cityHere->id]);
        PlayerProfile::query()->whereKey($awayProfileId)->update(['region_id' => $region->id, 'city_id' => $cityAway->id]);

        foreach ([$hereProfileId => $here, $awayProfileId => $away] as $profileId => $user) {
            RankingScore::query()->create([
                'leaderboard_id' => $board->id,
                'user_id' => $user->id,
                'player_profile_id' => $profileId,
                'points' => 10,
                'wins' => 1,
                'losses' => 0,
                'draws' => 0,
                'matches_played' => 1,
                'rank_position' => 1,
            ]);
        }

        $items = collect(
            $this->getJson("/api/v1/rankings/boards/{$board->id}/scores?city_id={$cityHere->id}&per_page=100")
                ->assertOk()
                ->json('data')
        );

        $this->assertTrue($items->contains(fn (array $e): bool => (int) $e['user_id'] === $hereProfileId));
        $this->assertFalse($items->contains(fn (array $e): bool => (int) $e['user_id'] === $awayProfileId));
    }

    private function ensureAccountProfileId(User $user): int
    {
        return (int) app(PlayerProfileSyncService::class)
            ->ensureAccountProfileFor($user)
            ->id;
    }
}
