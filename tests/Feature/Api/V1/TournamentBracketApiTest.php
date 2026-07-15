<?php

namespace Tests\Feature\Api\V1;

use App\Models\Tournament;
use App\Models\TournamentDoubleElimSetting;
use App\Models\TournamentFormat;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use App\Models\TournamentStation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TournamentBracketApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_list_and_show_rounds_stations_and_matches(): void
    {
        $organizer = User::factory()->create();
        $playerA = User::factory()->create();
        $playerB = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Bracket Read Cup',
            'status' => 'ongoing',
        ]);

        $round = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $station = TournamentStation::query()->create([
            'tournament_id' => $tournament->id,
            'name' => 'Station A',
            'live_stream_url' => 'https://example.com/live/station-a',
            'description' => 'Main stream table.',
            'is_active' => true,
        ]);

        $participant1 = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerA->id,
            'status' => 'active',
        ]);

        $participant2 = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerB->id,
            'status' => 'active',
        ]);

        $match = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round->id,
            'station_id' => $station->id,
            'participant1_id' => $participant1->id,
            'participant2_id' => $participant2->id,
            'status' => 'pending',
        ]);

        $this->getJson("/api/v1/tournaments/{$tournament->id}/rounds")
            ->assertOk()
            ->assertJsonPath('data.0.id', $round->id);

        $this->getJson("/api/v1/tournaments/{$tournament->id}/stations")
            ->assertOk()
            ->assertJsonPath('data.0.id', $station->id)
            ->assertJsonPath('data.0.live_stream_url', 'https://example.com/live/station-a')
            ->assertJsonPath('data.0.description', 'Main stream table.');

        $this->getJson("/api/v1/tournaments/{$tournament->id}/matches")
            ->assertOk()
            ->assertJsonPath('data.0.id', $match->id)
            ->assertJsonPath('data.0.round.id', $round->id)
            ->assertJsonPath('data.0.station.id', $station->id);

        $this->getJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $match->id);
    }

    public function test_organizer_can_crud_stations_while_non_organizer_cannot_write(): void
    {
        $organizer = User::factory()->create();
        $otherUser = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Stations Cup',
            'status' => 'ongoing',
        ]);

        Sanctum::actingAs($otherUser);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/stations", [
            'name' => 'Forbidden Station',
        ])->assertForbidden();

        Sanctum::actingAs($organizer);

        $create = $this->postJson("/api/v1/tournaments/{$tournament->id}/stations", [
            'name' => 'Station 1',
            'live_stream_url' => 'https://example.com/live/station-1',
            'description' => 'Front stream desk',
            'is_active' => true,
        ]);

        $create->assertCreated()
            ->assertJsonPath('data.name', 'Station 1')
            ->assertJsonPath('data.live_stream_url', 'https://example.com/live/station-1')
            ->assertJsonPath('data.description', 'Front stream desk');
        $stationId = (int) $create->json('data.id');

        $this->patchJson("/api/v1/tournaments/{$tournament->id}/stations/{$stationId}", [
            'name' => 'Station Updated',
            'live_stream_url' => 'https://example.com/live/station-updated',
            'description' => 'Updated stream desk',
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.live_stream_url', 'https://example.com/live/station-updated')
            ->assertJsonPath('data.description', 'Updated stream desk');

        $this->assertDatabaseHas('tournament_stations', [
            'id' => $stationId,
            'live_stream_url' => 'https://example.com/live/station-updated',
            'description' => 'Updated stream desk',
        ]);

        $this->deleteJson("/api/v1/tournaments/{$tournament->id}/stations/{$stationId}")
            ->assertNoContent();

        $this->assertDatabaseMissing('tournament_stations', ['id' => $stationId]);
    }

    public function test_organizer_can_report_match_result_and_propagate_winner_to_next_match(): void
    {
        $organizer = User::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $userC = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Result Report Cup',
            'status' => 'ongoing',
        ]);

        $round1 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
        ]);

        $round2 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 2,
            'bracket' => 'upper',
        ]);

        $playerA = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userA->id,
            'status' => 'active',
        ]);

        $playerB = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userB->id,
            'status' => 'active',
        ]);

        $playerC = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userC->id,
            'status' => 'active',
        ]);

        $nextMatch = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'participant1_id' => null,
            'participant2_id' => $playerC->id,
            'status' => 'pending',
        ]);

        $match = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round1->id,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerB->id,
            'next_match_id' => $nextMatch->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $update = $this->patchJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}", [
            'status' => 'ongoing',
        ]);
        $update->assertOk()->assertJsonPath('data.status', 'ongoing');

        $report = $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}/report-result", [
            'result' => 'p1',
            'participant1_score' => 3,
            'participant2_score' => 1,
        ]);

        $report->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.winner_player_id', $playerA->id)
            ->assertJsonPath('data.result', 'p1');

        $this->assertDatabaseHas('tournament_matches', [
            'id' => $match->id,
            'status' => 'completed',
            'winner_player_id' => $playerA->id,
            'result' => 'p1',
        ]);

        $this->assertDatabaseHas('tournament_matches', [
            'id' => $nextMatch->id,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerC->id,
        ]);

        $secondReport = $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}/report-result", [
            'result' => 'p1',
        ]);

        $secondReport->assertUnprocessable();
    }

    public function test_non_organizer_cannot_report_match_result(): void
    {
        $organizer = User::factory()->create();
        $otherUser = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Forbidden Result Cup',
            'status' => 'ongoing',
        ]);

        $match = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($otherUser);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}/report-result", [
            'result' => 'draw',
        ])->assertForbidden();
    }

    public function test_match_reporting_validation_and_completed_match_lock_are_enforced(): void
    {
        $organizer = User::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Validation Cup',
            'status' => 'ongoing',
        ]);

        $round = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
        ]);

        $playerA = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userA->id,
            'status' => 'active',
        ]);

        $playerB = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userB->id,
            'status' => 'active',
        ]);

        $match = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round->id,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerB->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $invalidWinner = $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}/report-result", [
            'result' => 'p1',
            'winner_player_id' => $playerB->id,
        ]);

        $invalidWinner->assertUnprocessable()
            ->assertJsonValidationErrors(['winner_player_id']);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}/report-result", [
            'result' => 'p1',
            'winner_player_id' => $playerA->id,
        ])->assertOk();

        $completedUpdate = $this->patchJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}", [
            'status' => 'pending',
        ]);

        $completedUpdate->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_match_reporting_requires_tournament_to_be_ongoing(): void
    {
        $organizer = User::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'State Gate Cup',
            'status' => 'draft',
        ]);

        $round = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $playerA = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userA->id,
            'status' => 'active',
        ]);

        $playerB = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userB->id,
            'status' => 'active',
        ]);

        $match = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round->id,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerB->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}/report-result", [
            'result' => 'p1',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['tournament_status']);
    }

    public function test_draw_policy_is_format_aware_for_match_reporting(): void
    {
        $organizer = User::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $singleElimination = TournamentFormat::query()->create(['name' => 'single_elimination']);
        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);

        $eliminationTournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $singleElimination->id,
            'title' => 'Elimination Draw Gate Cup',
            'status' => 'ongoing',
        ]);

        $elimRound = TournamentRound::query()->create([
            'tournament_id' => $eliminationTournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $elimP1 = TournamentPlayer::query()->create([
            'tournament_id' => $eliminationTournament->id,
            'user_id' => $userA->id,
            'status' => 'active',
        ]);
        $elimP2 = TournamentPlayer::query()->create([
            'tournament_id' => $eliminationTournament->id,
            'user_id' => $userB->id,
            'status' => 'active',
        ]);

        $elimMatch = TournamentMatch::query()->create([
            'tournament_id' => $eliminationTournament->id,
            'round_id' => $elimRound->id,
            'participant1_id' => $elimP1->id,
            'participant2_id' => $elimP2->id,
            'status' => 'pending',
        ]);

        $swissTournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $swiss->id,
            'title' => 'Swiss Draw Allowed Cup',
            'status' => 'ongoing',
        ]);

        $swissRound = TournamentRound::query()->create([
            'tournament_id' => $swissTournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
        ]);

        $swissP1 = TournamentPlayer::query()->create([
            'tournament_id' => $swissTournament->id,
            'user_id' => $userA->id,
            'status' => 'active',
        ]);
        $swissP2 = TournamentPlayer::query()->create([
            'tournament_id' => $swissTournament->id,
            'user_id' => $userB->id,
            'status' => 'active',
        ]);

        $swissMatch = TournamentMatch::query()->create([
            'tournament_id' => $swissTournament->id,
            'round_id' => $swissRound->id,
            'participant1_id' => $swissP1->id,
            'participant2_id' => $swissP2->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $this->postJson("/api/v1/tournaments/{$eliminationTournament->id}/matches/{$elimMatch->id}/report-result", [
            'result' => 'draw',
        ])->assertUnprocessable()->assertJsonValidationErrors(['result']);

        $this->postJson("/api/v1/tournaments/{$swissTournament->id}/matches/{$swissMatch->id}/report-result", [
            'result' => 'draw',
            'participant1_score' => 1,
            'participant2_score' => 1,
        ])->assertOk()
            ->assertJsonPath('data.result', 'draw')
            ->assertJsonPath('data.winner_player_id', null)
            ->assertJsonPath('data.status', 'completed');
    }

    public function test_double_elimination_report_propagates_loser_to_loser_next_match(): void
    {
        $organizer = User::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $userC = User::factory()->create();

        $doubleElimination = TournamentFormat::query()->create(['name' => 'double_elimination']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $doubleElimination->id,
            'title' => 'Double Elim Loser Flow Cup',
            'status' => 'ongoing',
        ]);

        $upperRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'double_elimination',
        ]);

        $lowerRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'lower',
            'bracket_type' => 'double_elimination',
        ]);

        $playerA = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userA->id,
            'status' => 'active',
        ]);

        $playerB = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userB->id,
            'status' => 'active',
        ]);

        $playerC = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $userC->id,
            'status' => 'active',
        ]);

        $loserNextMatch = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $lowerRound->id,
            'participant1_id' => null,
            'participant2_id' => $playerC->id,
            'status' => 'pending',
        ]);

        $match = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $upperRound->id,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerB->id,
            'loser_next_match_id' => $loserNextMatch->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}/report-result", [
            'result' => 'p1',
            'participant1_score' => 2,
            'participant2_score' => 0,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.winner_player_id', $playerA->id);

        $this->assertDatabaseHas('tournament_matches', [
            'id' => $loserNextMatch->id,
            'participant1_id' => $playerB->id,
            'participant2_id' => $playerC->id,
        ]);
    }

    public function test_single_elimination_semifinal_losers_feed_third_place_match(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(4)->create();

        $singleElimination = TournamentFormat::query()->create(['name' => 'single_elimination']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $singleElimination->id,
            'title' => 'Placement Feed Cup',
            'status' => 'ongoing',
            'has_placement_matches' => true,
        ]);

        $semifinalRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $finalRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 2,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $placementRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 2,
            'group_name' => '3rd Place Match',
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $playerA = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $users[0]->id,
            'status' => 'active',
        ]);
        $playerB = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $users[1]->id,
            'status' => 'active',
        ]);
        $playerC = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $users[2]->id,
            'status' => 'active',
        ]);
        $playerD = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $users[3]->id,
            'status' => 'active',
        ]);

        $finalMatch = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $finalRound->id,
            'status' => 'pending',
        ]);

        $thirdPlaceMatch = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $placementRound->id,
            'placement_match_for' => 3,
            'status' => 'pending',
        ]);

        $semifinal1 = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $semifinalRound->id,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerB->id,
            'next_match_id' => $finalMatch->id,
            'status' => 'pending',
        ]);

        $semifinal2 = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $semifinalRound->id,
            'participant1_id' => $playerC->id,
            'participant2_id' => $playerD->id,
            'next_match_id' => $finalMatch->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$semifinal1->id}/report-result", [
            'result' => 'p1',
            'participant1_score' => 2,
            'participant2_score' => 0,
        ])->assertOk();

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$semifinal2->id}/report-result", [
            'result' => 'p2',
            'participant1_score' => 1,
            'participant2_score' => 2,
        ])->assertOk();

        $this->assertDatabaseHas('tournament_matches', [
            'id' => $finalMatch->id,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerD->id,
        ]);

        $thirdPlace = TournamentMatch::query()->findOrFail($thirdPlaceMatch->id);
        $thirdParticipants = [(int) $thirdPlace->participant1_id, (int) $thirdPlace->participant2_id];
        sort($thirdParticipants);

        $expectedLosers = [(int) $playerB->id, (int) $playerC->id];
        sort($expectedLosers);

        $this->assertSame($expectedLosers, $thirdParticipants);
    }

    public function test_double_elimination_reset_final_activates_only_when_lower_finalist_wins_grand_final(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(3)->create();

        $doubleElimination = TournamentFormat::query()->create(['name' => 'double_elimination']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $doubleElimination->id,
            'title' => 'Grand Finals Reset Cup',
            'status' => 'ongoing',
        ]);

        TournamentDoubleElimSetting::query()->create([
            'tournament_id' => $tournament->id,
            'split_participants' => false,
            'grand_finals_mode' => 'reset',
        ]);

        $upperRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 3,
            'bracket' => 'upper',
            'bracket_type' => 'double_elimination',
        ]);

        $lowerRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 4,
            'bracket' => 'lower',
            'bracket_type' => 'double_elimination',
        ]);

        $grandFinalRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 5,
            'bracket' => 'upper',
            'bracket_type' => 'double_elimination',
        ]);

        $resetRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 6,
            'bracket' => 'upper',
            'bracket_type' => 'double_elimination',
        ]);

        $upperChampion = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $users[0]->id,
            'status' => 'active',
        ]);

        $lowerFinalist = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $users[1]->id,
            'status' => 'active',
        ]);

        $extraPlayer = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $users[2]->id,
            'status' => 'active',
        ]);

        $grandFinal = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $grandFinalRound->id,
            'participant1_id' => $upperChampion->id,
            'participant2_id' => $lowerFinalist->id,
            'next_match_id' => null,
            'status' => 'pending',
        ]);

        $resetFinal = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $resetRound->id,
            'status' => 'pending',
        ]);

        $grandFinal->next_match_id = $resetFinal->id;
        $grandFinal->save();

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $upperRound->id,
            'participant1_id' => $upperChampion->id,
            'participant2_id' => $extraPlayer->id,
            'winner_player_id' => $upperChampion->id,
            'result' => 'p1',
            'next_match_id' => $grandFinal->id,
            'status' => 'completed',
            'finished_at' => now(),
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $lowerRound->id,
            'participant1_id' => $lowerFinalist->id,
            'participant2_id' => $extraPlayer->id,
            'winner_player_id' => $lowerFinalist->id,
            'result' => 'p1',
            'next_match_id' => $grandFinal->id,
            'status' => 'completed',
            'finished_at' => now(),
        ]);

        Sanctum::actingAs($organizer);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$grandFinal->id}/report-result", [
            'result' => 'p2',
            'participant1_score' => 1,
            'participant2_score' => 2,
        ])->assertOk();

        $resetMatchAfterLowerWin = TournamentMatch::query()->findOrFail($resetFinal->id);
        $resetParticipants = [(int) $resetMatchAfterLowerWin->participant1_id, (int) $resetMatchAfterLowerWin->participant2_id];
        sort($resetParticipants);

        $expectedParticipants = [(int) $upperChampion->id, (int) $lowerFinalist->id];
        sort($expectedParticipants);

        $this->assertSame($expectedParticipants, $resetParticipants);

        $grandFinal2 = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $grandFinalRound->id,
            'participant1_id' => $upperChampion->id,
            'participant2_id' => $lowerFinalist->id,
            'status' => 'pending',
        ]);

        $resetFinal2 = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $resetRound->id,
            'status' => 'pending',
        ]);

        $grandFinal2->next_match_id = $resetFinal2->id;
        $grandFinal2->save();

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $upperRound->id,
            'participant1_id' => $upperChampion->id,
            'participant2_id' => $extraPlayer->id,
            'winner_player_id' => $upperChampion->id,
            'result' => 'p1',
            'next_match_id' => $grandFinal2->id,
            'status' => 'completed',
            'finished_at' => now(),
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $lowerRound->id,
            'participant1_id' => $lowerFinalist->id,
            'participant2_id' => $extraPlayer->id,
            'winner_player_id' => $lowerFinalist->id,
            'result' => 'p1',
            'next_match_id' => $grandFinal2->id,
            'status' => 'completed',
            'finished_at' => now(),
        ]);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$grandFinal2->id}/report-result", [
            'result' => 'p1',
            'participant1_score' => 2,
            'participant2_score' => 0,
        ])->assertOk();

        $this->assertDatabaseHas('tournament_matches', [
            'id' => $resetFinal2->id,
            'participant1_id' => null,
            'participant2_id' => null,
            'status' => 'pending',
        ]);
    }

    public function test_single_elimination_quarterfinal_losers_feed_fifth_place_match_when_start_is_five(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(8)->create();

        $singleElimination = TournamentFormat::query()->create(['name' => 'single_elimination']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $singleElimination->id,
            'title' => 'Placement 5 Feed Cup',
            'status' => 'ongoing',
            'has_placement_matches' => true,
            'placement_match_start' => 5,
        ]);

        $quarterFinalRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $semiFinalRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 2,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $finalRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 3,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $players = collect($users)->map(fn (User $user): TournamentPlayer => TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]));

        $semiFinalA = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $semiFinalRound->id,
            'status' => 'pending',
        ]);

        $semiFinalB = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $semiFinalRound->id,
            'status' => 'pending',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $finalRound->id,
            'status' => 'pending',
        ]);

        $fifthPlaceMatch = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $finalRound->id,
            'placement_match_for' => 5,
            'status' => 'pending',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $quarterFinalRound->id,
            'participant1_id' => $players[0]->id,
            'participant2_id' => $players[1]->id,
            'next_match_id' => $semiFinalA->id,
            'status' => 'pending',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $quarterFinalRound->id,
            'participant1_id' => $players[2]->id,
            'participant2_id' => $players[3]->id,
            'next_match_id' => $semiFinalA->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $quarterFinalMatches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $quarterFinalRound->id)
            ->orderBy('id')
            ->get();

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$quarterFinalMatches[0]->id}/report-result", [
            'result' => 'p1',
            'participant1_score' => 2,
            'participant2_score' => 0,
        ])->assertOk();

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$quarterFinalMatches[1]->id}/report-result", [
            'result' => 'p2',
            'participant1_score' => 1,
            'participant2_score' => 2,
        ])->assertOk();

        $fifth = TournamentMatch::query()->findOrFail($fifthPlaceMatch->id);
        $participants = [(int) $fifth->participant1_id, (int) $fifth->participant2_id];
        sort($participants);

        $expected = [(int) $players[1]->id, (int) $players[2]->id];
        sort($expected);

        $this->assertSame($expected, $participants);
    }

    public function test_double_stage_finals_does_not_generate_unfillable_placement_match_for_bye_bracket(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(8)->create();

        $singleElimination = TournamentFormat::query()->create(['name' => 'single_elimination']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $singleElimination->id,
            'title' => 'Double Stage Placement Cup',
            'status' => 'ongoing',
            'has_placement_matches' => true,
        ]);

        // A group-stage round marks this as a double-stage tournament: the placement
        // ladder must be sized to the finals-bracket entrants (6 here: 4 real + 2 byes),
        // not the full 8-player group roster.
        TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'group_number' => 1,
            'bracket_type' => 'swiss',
        ]);

        $quarterFinalRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 2,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $semiFinalRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 3,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $finalRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 4,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $players = collect($users)->map(fn (User $user): TournamentPlayer => TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]));

        $semiFinalA = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $semiFinalRound->id,
            'status' => 'pending',
        ]);

        $semiFinalB = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $semiFinalRound->id,
            'status' => 'pending',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $finalRound->id,
            'status' => 'pending',
        ]);

        // Two real quarterfinals (each yields a loser) + two byes (no losers). Only two
        // quarterfinal losers can ever exist, so a 7th-place match would be unfillable.
        $realQuarterFinalA = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $quarterFinalRound->id,
            'participant1_id' => $players[0]->id,
            'participant2_id' => $players[1]->id,
            'next_match_id' => $semiFinalA->id,
            'status' => 'pending',
        ]);

        $realQuarterFinalB = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $quarterFinalRound->id,
            'participant1_id' => $players[2]->id,
            'participant2_id' => $players[3]->id,
            'next_match_id' => $semiFinalB->id,
            'status' => 'pending',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $quarterFinalRound->id,
            'participant1_id' => $players[4]->id,
            'is_bye' => true,
            'winner_player_id' => $players[4]->id,
            'next_match_id' => $semiFinalA->id,
            'status' => 'completed',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $quarterFinalRound->id,
            'participant1_id' => $players[5]->id,
            'is_bye' => true,
            'winner_player_id' => $players[5]->id,
            'next_match_id' => $semiFinalB->id,
            'status' => 'completed',
        ]);

        Sanctum::actingAs($organizer);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$realQuarterFinalA->id}/report-result", [
            'result' => 'p1',
            'participant1_score' => 2,
            'participant2_score' => 0,
        ])->assertOk();

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$realQuarterFinalB->id}/report-result", [
            'result' => 'p2',
            'participant1_score' => 1,
            'participant2_score' => 2,
        ])->assertOk();

        // The two quarterfinal losers fill the 5th-place match; no unfillable
        // 7th-place match is created.
        $this->assertDatabaseMissing('tournament_matches', [
            'tournament_id' => $tournament->id,
            'placement_match_for' => 7,
        ]);

        $fifthPlaceMatch = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('placement_match_for', 5)
            ->firstOrFail();

        $participants = [(int) $fifthPlaceMatch->participant1_id, (int) $fifthPlaceMatch->participant2_id];
        sort($participants);

        $expected = [(int) $players[1]->id, (int) $players[2]->id];
        sort($expected);

        $this->assertSame($expected, $participants);
    }

    public function test_single_elimination_creates_tenth_place_match_when_configured_and_assigns_loser(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(16)->create();

        $singleElimination = TournamentFormat::query()->create(['name' => 'single_elimination']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $singleElimination->id,
            'title' => 'Placement 10 Auto Create Cup',
            'status' => 'ongoing',
            'has_placement_matches' => true,
            'placement_match_start' => 10,
        ]);

        $round1 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $round2 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 2,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 3,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 4,
            'bracket' => 'upper',
            'bracket_type' => 'single_elimination',
        ]);

        $players = collect($users)->map(fn (User $user): TournamentPlayer => TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]));

        $nextMatch = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round2->id,
            'status' => 'pending',
        ]);

        $sourceMatch = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round1->id,
            'participant1_id' => $players[0]->id,
            'participant2_id' => $players[1]->id,
            'next_match_id' => $nextMatch->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$sourceMatch->id}/report-result", [
            'result' => 'p1',
            'participant1_score' => 2,
            'participant2_score' => 0,
        ])->assertOk();

        $this->assertDatabaseHas('tournament_matches', [
            'tournament_id' => $tournament->id,
            'placement_match_for' => 10,
        ]);

        $placement10 = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('placement_match_for', 10)
            ->firstOrFail();

        $participants = [(int) $placement10->participant1_id, (int) $placement10->participant2_id];
        $this->assertContains((int) $players[1]->id, $participants);
    }
}
