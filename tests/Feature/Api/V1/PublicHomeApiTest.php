<?php

namespace Tests\Feature\Api\V1;

use App\Models\PlayerProfile;
use App\Models\RankingBoard;
use App\Models\RankingScore;
use App\Models\RankingType;
use App\Models\Tournament;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicHomeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_home_returns_upcoming_tournaments_and_top_bladers(): void
    {
        $organizer = User::factory()->create();

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Soonest Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(2),
        ]);

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Later Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(5),
        ]);

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Completed Cup',
            'status' => 'completed',
            'starts_at' => now()->subDays(5),
        ]);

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

        $firstProfile = $this->createUserWithProfile('Alpha Blader');
        $secondProfile = $this->createUserWithProfile('Beta Blader');

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'player_profile_id' => $firstProfile->id,
            'user_id' => $firstProfile->owner_user_id,
            'points' => 200,
            'rank_position' => 1,
        ]);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'player_profile_id' => $secondProfile->id,
            'user_id' => $secondProfile->owner_user_id,
            'points' => 120,
            'rank_position' => 2,
        ]);

        $this->getJson('/api/v1/public-home')
            ->assertOk()
            ->assertJsonCount(2, 'tournaments')
            ->assertJsonCount(2, 'top_bladers')
            ->assertJsonPath('tournaments.0.title', 'Soonest Cup')
            ->assertJsonPath('tournaments.1.title', 'Later Cup')
            ->assertJsonPath('top_bladers.0.name', 'Alpha Blader')
            ->assertJsonPath('top_bladers.0.rank', 1)
            ->assertJsonPath('top_bladers.0.points_label', '200 PTS')
            ->assertJsonPath('top_bladers.1.name', 'Beta Blader')
            ->assertJsonPath('top_bladers.1.rank', 2);
    }

    public function test_public_home_returns_empty_top_bladers_when_no_active_board_exists(): void
    {
        $organizer = User::factory()->create();

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Only Tournament',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(1),
        ]);

        $this->getJson('/api/v1/public-home')
            ->assertOk()
            ->assertJsonCount(1, 'tournaments')
            ->assertJsonPath('tournaments.0.title', 'Only Tournament')
            ->assertJsonPath('top_bladers', []);
    }

    private function createUserWithProfile(string $bladerName): PlayerProfile
    {
        $user = User::factory()->create([
            'blader_name' => $bladerName,
        ]);

        return app(PlayerProfileSyncService::class)->ensureAccountProfileFor($user);
    }
}
