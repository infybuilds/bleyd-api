<?php

namespace Tests\Feature\Api\V1;

use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Tournament\TournamentFlowTestCase;

class TournamentSingleEliminationStandingsTest extends TournamentFlowTestCase
{
    /**
     * 6-player single-elimination end-to-end: verify W-L-D columns, row values,
     * and tournament_players.wins/losses persistence after completing all matches.
     */
    public function test_single_elimination_standings_include_match_w_l_t_column_and_values(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(6);

        $tournament = $this->createTournament($organizer, 'single_elimination');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        // 6 players -> bracket size 8, 3 rounds (QF/SF/F)
        $this->assertEquals(8, $data['meta']['bracket_size']);
        $this->assertEquals(3, $data['meta']['rounds_created']);

        // Walk through all rounds (p1 wins each)
        $this->reportAllRoundsToCompletion($tournament, $organizer);

        // Complete the tournament
        $this->completeTournament($tournament, $organizer);

        // Fetch standings
        Sanctum::actingAs($organizer);
        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings");
        $response->assertOk();

        $standingsData = $response->json('data');

        // (a) Response columns include 'match_w_l_t'
        $this->assertContains('match_w_l_t', $standingsData['columns']);

        // (b) Standings rows exist and each has a match_w_l_t formatted string
        $standings = $standingsData['standings'];
        $this->assertNotEmpty($standings);

        foreach ($standings as $row) {
            $this->assertArrayHasKey('match_w_l_t', $row);
            $this->assertMatchesRegularExpression('/^\d+ - \d+ - \d+$/', $row['match_w_l_t']);
            $this->assertArrayHasKey('wins', $row);
            $this->assertArrayHasKey('losses', $row);
            $this->assertArrayHasKey('draws', $row);
        }

        // (c) At least some players should have non-zero wins or losses
        $totalWins = 0;
        $totalLosses = 0;
        foreach ($standings as $row) {
            if ($row['status'] !== 'active') {
                continue;
            }
            $totalWins += $row['wins'];
            $totalLosses += $row['losses'];
        }
        $this->assertGreaterThan(0, $totalWins, 'Some active players should have wins after completing the bracket.');
        $this->assertGreaterThan(0, $totalLosses, 'Some active players should have losses after completing the bracket.');

        // (d) tournament_players.wins/losses are non-zero for at least one player
        $playersWithWins = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('wins', '>', 0)
            ->count();
        $this->assertGreaterThan(0, $playersWithWins, 'At least one tournament_player should have wins > 0 in DB.');

        $playersWithLosses = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('losses', '>', 0)
            ->count();
        $this->assertGreaterThan(0, $playersWithLosses, 'At least one tournament_player should have losses > 0 in DB.');
    }

    /**
     * BYE matches should NOT count toward wins/losses for elimination standings.
     */
    public function test_single_elimination_standings_exclude_bye_matches_from_w_l_d(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(6);

        $tournament = $this->createTournament($organizer, 'single_elimination');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $this->startTournament($tournament, $organizer);

        // There should be 2 BYE matches in round 1
        $byeMatches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->get();
        $this->assertCount(2, $byeMatches);

        // Get the players who received BYEs (auto-advanced)
        $byeWinnerIds = $byeMatches->pluck('winner_player_id')->map(fn ($id) => (int) $id)->all();
        $this->assertCount(2, $byeWinnerIds);

        // Before any real matches are played, check standings
        Sanctum::actingAs($organizer);
        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings");
        $response->assertOk();

        $standings = $response->json('data.standings');

        // Find the BYE-advanced players in standings
        foreach ($standings as $row) {
            if (in_array((int) $row['participant_id'], $byeWinnerIds, true)) {
                // BYE-advanced players should have 0 wins (BYE excluded)
                $this->assertEquals(0, $row['wins'], "BYE-advanced player {$row['participant_id']} should have 0 wins (BYE excluded).");
            }
        }
    }
}
