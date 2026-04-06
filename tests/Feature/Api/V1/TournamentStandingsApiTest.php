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
        $users = User::factory()->count(6)->create();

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
            'points_game_win' => 0.0,
            'points_game_tie' => 0.5,
            'points_bye' => 1.0,
            'ranking_mode' => 'match_wins',
            'tie_break_1' => 'game_set_difference',
            'tie_break_2' => 'game_set_wins',
            'tie_break_3' => 'median_buchholz',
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

        [$p1, $p2, $p3, $p4, $p5, $p6] = $players->all();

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
            'round_id' => $round1->id,
            'match_number' => 3,
            'participant1_id' => $p5->id,
            'participant2_id' => $p6->id,
            'participant1_score' => 3,
            'participant2_score' => 0,
            'winner_player_id' => $p5->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'match_number' => 1,
            'participant1_id' => $p4->id,
            'participant2_id' => $p1->id,
            'participant1_score' => 3,
            'participant2_score' => 1,
            'winner_player_id' => $p4->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'match_number' => 2,
            'participant1_id' => $p2->id,
            'participant2_id' => $p6->id,
            'participant1_score' => 3,
            'participant2_score' => 0,
            'winner_player_id' => $p2->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'match_number' => 3,
            'participant1_id' => $p5->id,
            'participant2_id' => $p3->id,
            'participant1_score' => 1,
            'participant2_score' => 0,
            'winner_player_id' => $p5->id,
            'status' => 'completed',
        ]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings");

        $response->assertOk()
            ->assertJsonPath('data.mode', 'swiss')
            ->assertJsonPath('data.columns.0', 'rank')
            ->assertJsonPath('data.columns.4', 'pts_scored')
            ->assertJsonPath('data.standings.0.participant_id', $p5->id)
            ->assertJsonPath('data.standings.1.match_w_l_t', '1 - 1 - 0');

        $standings = $response->json('data.standings');
        $participantIds = array_column($standings, 'participant_id');
        $standingsByParticipantId = [];

        foreach ($standings as $row) {
            $standingsByParticipantId[$row['participant_id']] = $row;
        }

        $this->assertSame(4, $standingsByParticipantId[$p1->id]['pts_scored']);
        $this->assertSame(3, $standingsByParticipantId[$p3->id]['pts_scored']);
        $this->assertSame(2, $standingsByParticipantId[$p3->id]['pts_diff']);
        $this->assertSame(0, $standingsByParticipantId[$p2->id]['pts_diff']);
        $this->assertLessThan(
            array_search($p1->id, $participantIds, true),
            array_search($p3->id, $participantIds, true)
        );
        $this->assertLessThan(
            array_search($p2->id, $participantIds, true),
            array_search($p1->id, $participantIds, true)
        );
        $this->assertLessThan(
            array_search($p4->id, $participantIds, true),
            array_search($p2->id, $participantIds, true)
        );
        $this->assertLessThan(
            (float) $standingsByParticipantId[$p3->id]['buchholz'],
            (float) $standingsByParticipantId[$p1->id]['buchholz']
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
            'tie_break_1' => 'game_set_difference',
            'tie_break_2' => 'wins_vs_tied_participants',
            'tie_break_3' => 'game_set_wins',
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
            'participant2_score' => 1,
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
            ->assertJsonPath('data.standings.1.participant_id', $p2->id)
            ->assertJsonPath('data.standings.2.participant_id', $p1->id)
            ->assertJsonPath('data.standings.1.played', 2)
            ->assertJsonPath('data.standings.1.remaining', 1)
            ->assertJsonPath('data.standings.1.set_wins', 4);
    }

    public function test_swiss_wins_vs_tied_participants_recomputes_for_remaining_tied_subset(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(4)->create();

        $format = TournamentFormat::query()->create(['name' => 'swiss']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $format->id,
            'title' => 'Swiss Head to Head Parity Cup',
            'status' => 'ongoing',
        ]);

        TournamentSwissSetting::query()->create([
            'tournament_id' => $tournament->id,
            'points_match_win' => 1.0,
            'points_match_tie' => 0.5,
            'points_game_win' => 0.0,
            'points_game_tie' => 0.0,
            'points_bye' => 1.0,
            'ranking_mode' => 'standings_points',
            'tie_break_1' => 'game_set_difference',
            'tie_break_2' => 'wins_vs_tied_participants',
            'tie_break_3' => 'game_set_wins',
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

        $round3 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 3,
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round1->id,
            'match_number' => 1,
            'participant1_id' => $p1->id,
            'participant2_id' => $p4->id,
            'participant1_score' => 3,
            'participant2_score' => 0,
            'winner_player_id' => $p1->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round1->id,
            'match_number' => 2,
            'participant1_id' => $p2->id,
            'participant2_id' => $p3->id,
            'participant1_score' => 3,
            'participant2_score' => 1,
            'winner_player_id' => $p2->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'match_number' => 1,
            'participant1_id' => $p2->id,
            'participant2_id' => $p4->id,
            'participant1_score' => 3,
            'participant2_score' => 0,
            'winner_player_id' => $p2->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'match_number' => 2,
            'participant1_id' => $p3->id,
            'participant2_id' => $p1->id,
            'participant1_score' => 3,
            'participant2_score' => 2,
            'winner_player_id' => $p3->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round3->id,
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
            'round_id' => $round3->id,
            'match_number' => 2,
            'participant1_id' => $p3->id,
            'participant2_id' => $p4->id,
            'participant1_score' => 3,
            'participant2_score' => 0,
            'winner_player_id' => $p3->id,
            'status' => 'completed',
        ]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings");

        $response->assertOk()
            ->assertJsonPath('data.mode', 'swiss')
            ->assertJsonPath('data.standings.0.participant_id', $p1->id)
            ->assertJsonPath('data.standings.1.participant_id', $p2->id)
            ->assertJsonPath('data.standings.2.participant_id', $p3->id)
            ->assertJsonPath('data.standings.1.tb', 1)
            ->assertJsonPath('data.standings.2.tb', 0);
    }

    public function test_round_robin_wins_vs_tied_participants_recomputes_for_remaining_tied_subset(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(4)->create();

        $format = TournamentFormat::query()->create(['name' => 'round_robin']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $format->id,
            'title' => 'Round Robin Head to Head Parity Cup',
            'status' => 'ongoing',
        ]);

        TournamentRoundRobinSetting::query()->create([
            'tournament_id' => $tournament->id,
            'rounds_per_opponent' => 1,
            'ranking_mode' => 'standings_points',
            'tie_break_1' => 'game_set_difference',
            'tie_break_2' => 'wins_vs_tied_participants',
            'tie_break_3' => 'game_set_wins',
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

        $round3 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 3,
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
            'participant1_id' => $p2->id,
            'participant2_id' => $p3->id,
            'participant1_score' => 3,
            'participant2_score' => 1,
            'winner_player_id' => $p2->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'match_number' => 2,
            'participant1_id' => $p4->id,
            'participant2_id' => $p1->id,
            'participant1_score' => 0,
            'participant2_score' => 3,
            'winner_player_id' => $p1->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round3->id,
            'match_number' => 1,
            'participant1_id' => $p3->id,
            'participant2_id' => $p1->id,
            'participant1_score' => 3,
            'participant2_score' => 2,
            'winner_player_id' => $p3->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round3->id,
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
            ->assertJsonPath('data.standings.0.participant_id', $p1->id)
            ->assertJsonPath('data.standings.1.participant_id', $p2->id)
            ->assertJsonPath('data.standings.2.participant_id', $p3->id)
            ->assertJsonPath('data.standings.1.tb', 1)
            ->assertJsonPath('data.standings.2.tb', 0);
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
