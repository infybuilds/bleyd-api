<?php

namespace Tests\Feature\Api\V1;

use App\Models\Tournament;
use App\Models\TournamentFormat;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use App\Models\TournamentRoundRobinSetting;
use App\Models\TournamentSwissSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TournamentStandingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_swiss_standings_endpoint_returns_expected_columns_and_order(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(4)->create();

        $format = TournamentFormat::query()->create(['name' => 'swiss']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $format->id,
            'title' => 'Swiss Standings Cup',
            'status' => 'ongoing',
        ]);

        TournamentSwissSetting::query()->create([
            'tournament_id' => $tournament->id,
            'points_match_win' => 1.0,
            'points_match_tie' => 0.5,
            'points_game_win' => 0.25,
            'points_game_tie' => 0.5,
            'points_bye' => 1.0,
        ]);

        $players = collect($users)->values()->map(
            fn (User $user, int $idx): TournamentPlayer => TournamentPlayer::query()->create([
                'tournament_id' => $tournament->id,
                'user_id' => $user->id,
                'status' => 'active',
                'seed' => $idx + 1,
                'column_num' => 1,
            ])
        );

        [$p1, $p2, $p3, $p4] = $players->all();

        $round1 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
        ]);

        $round2 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 2,
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round1->id,
            'match_number' => 1,
            'participant1_id' => $p1->id,
            'participant2_id' => $p2->id,
            'participant1_score' => 2,
            'participant2_score' => 0,
            'winner_player_id' => $p1->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round1->id,
            'match_number' => 2,
            'participant1_id' => $p3->id,
            'participant2_id' => $p4->id,
            'participant1_score' => 2,
            'participant2_score' => 0,
            'winner_player_id' => $p3->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'match_number' => 1,
            'participant1_id' => $p3->id,
            'participant2_id' => $p1->id,
            'participant1_score' => 2,
            'participant2_score' => 0,
            'winner_player_id' => $p3->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'match_number' => 2,
            'participant1_id' => $p2->id,
            'participant2_id' => $p4->id,
            'participant1_score' => 2,
            'participant2_score' => 0,
            'winner_player_id' => $p2->id,
            'status' => 'completed',
        ]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings");

        $response->assertOk()
            ->assertJsonPath('data.mode', 'swiss')
            ->assertJsonPath('data.columns.0', 'rank')
            ->assertJsonPath('data.standings.0.participant_id', $p3->id)
            ->assertJsonPath('data.standings.1.participant_id', $p1->id)
            ->assertJsonPath('data.standings.2.participant_id', $p2->id)
            ->assertJsonPath('data.standings.0.match_w_l_t', '2 - 0 - 0');

        $standings = $response->json('data.standings');

        $this->assertGreaterThan(
            (float) $standings[2]['buchholz'],
            (float) $standings[1]['buchholz']
        );
    }

    public function test_round_robin_standings_endpoint_returns_expected_columns_and_order(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(4)->create();

        $format = TournamentFormat::query()->create(['name' => 'round_robin']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $format->id,
            'title' => 'Round Robin Standings Cup',
            'status' => 'ongoing',
        ]);

        TournamentRoundRobinSetting::query()->create([
            'tournament_id' => $tournament->id,
            'rounds_per_opponent' => 1,
            'ranking_mode' => 'standings_points',
            'points_match_win' => 2.0,
            'points_match_tie' => 1.0,
            'points_game_win' => 0.0,
            'points_game_tie' => 0.0,
            'points_bye' => 2.0,
        ]);

        $players = collect($users)->values()->map(
            fn (User $user, int $idx): TournamentPlayer => TournamentPlayer::query()->create([
                'tournament_id' => $tournament->id,
                'user_id' => $user->id,
                'status' => 'active',
                'seed' => $idx + 1,
                'column_num' => 1,
            ])
        );

        [$p1, $p2, $p3, $p4] = $players->all();

        $round1 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'round_robin',
        ]);

        $round2 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 2,
            'bracket' => 'upper',
            'bracket_type' => 'round_robin',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round1->id,
            'match_number' => 1,
            'participant1_id' => $p1->id,
            'participant2_id' => $p2->id,
            'participant1_score' => 3,
            'participant2_score' => 0,
            'winner_player_id' => $p1->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round1->id,
            'match_number' => 2,
            'participant1_id' => $p3->id,
            'participant2_id' => $p4->id,
            'participant1_score' => 3,
            'participant2_score' => 0,
            'winner_player_id' => $p3->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'match_number' => 1,
            'participant1_id' => $p3->id,
            'participant2_id' => $p1->id,
            'participant1_score' => 3,
            'participant2_score' => 0,
            'winner_player_id' => $p3->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'match_number' => 2,
            'participant1_id' => $p2->id,
            'participant2_id' => $p4->id,
            'participant1_score' => 3,
            'participant2_score' => 0,
            'winner_player_id' => $p2->id,
            'status' => 'completed',
        ]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings");

        $response->assertOk()
            ->assertJsonPath('data.mode', 'round_robin')
            ->assertJsonPath('data.columns.1', 'participant')
            ->assertJsonPath('data.columns.2', 'played')
            ->assertJsonPath('data.standings.0.participant_id', $p3->id)
            ->assertJsonPath('data.standings.1.participant_id', $p1->id)
            ->assertJsonPath('data.standings.2.participant_id', $p2->id)
            ->assertJsonPath('data.standings.1.played', 2)
            ->assertJsonPath('data.standings.1.remaining', 1)
            ->assertJsonPath('data.standings.1.set_wins', 3);
    }

    public function test_reporting_swiss_match_syncs_player_stats_and_ranks(): void
    {
        $organizer = User::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $format = TournamentFormat::query()->create(['name' => 'swiss']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $format->id,
            'title' => 'Swiss Sync Cup',
            'status' => 'ongoing',
        ]);

        TournamentSwissSetting::query()->create([
            'tournament_id' => $tournament->id,
            'points_match_win' => 1.0,
            'points_match_tie' => 0.5,
            'points_game_win' => 0.0,
            'points_game_tie' => 0.0,
            'points_bye' => 1.0,
        ]);

        $round = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
        ]);

        $playerA = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userA->id,
            'status' => 'active',
            'seed' => 1,
            'column_num' => 1,
        ]);

        $playerB = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userB->id,
            'status' => 'active',
            'seed' => 2,
            'column_num' => 1,
        ]);

        $match = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round->id,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerB->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}/report-result", [
            'result' => 'p1',
            'participant1_score' => 3,
            'participant2_score' => 1,
        ])->assertOk();

        $this->assertDatabaseHas('tournament_players', [
            'id' => $playerA->id,
            'wins' => 1,
            'losses' => 0,
            'draws' => 0,
            'score' => 1.000000,
            'final_rank' => 1,
        ]);

        $this->assertDatabaseHas('tournament_players', [
            'id' => $playerB->id,
            'wins' => 0,
            'losses' => 1,
            'draws' => 0,
            'score' => 0.000000,
            'final_rank' => 2,
        ]);
    }
}
