<?php

namespace Tests\Feature\Tournament;

use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use Laravel\Sanctum\Sanctum;

/**
 * Double elimination bracket is generated as an upper-bracket-only structure
 * (same as single elimination) with bracket_type = 'double_elimination'.
 * Lower bracket rounds and loser_next_match_id linkages are not auto-generated
 * by StartTournamentService — the service only generates the upper bracket skeleton.
 * Tests therefore assert the bracket_type, bracket_size, and round structure,
 * and walk the upper bracket to completion.
 */
class DoubleEliminationFlowTest extends TournamentFlowTestCase
{
    public function test_double_elimination_full_flow_20_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(20);

        $tournament = $this->createTournament($organizer, 'double_elimination', 'single_stage');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        // Bracket size for 20 = 32, 5 rounds (upper bracket skeleton)
        $this->assertEquals(32, $data['meta']['bracket_size']);
        $this->assertEquals(14, $data['meta']['rounds_created']); // upper 5 + lower 8 + grand finals 1
        $this->assertEquals(5, $data['meta']['upper_rounds']);
        $this->assertEquals(8, $data['meta']['lower_rounds']);
        $this->assertEquals('double_elimination', $data['meta']['mode']);

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'ongoing',
        ]);

        // All generated rounds have bracket_type = double_elimination
        $rounds = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->get();

        foreach ($rounds as $round) {
            $this->assertEquals('double_elimination', $round->bracket_type);
        }

        // Round 1: 16 matches, 12 byes
        $round1 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 1)
            ->firstOrFail();

        $round1MatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round1->id)
            ->count();
        $this->assertEquals(16, $round1MatchCount);

        $byeCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->count();
        $this->assertEquals(12, $byeCount);

        // Mark one player inactive
        $inactivePlayer = $players[0];
        $this->markPlayerInactive($tournament, $inactivePlayer, $organizer);
        $this->assertDatabaseHas('tournament_players', [
            'id' => $inactivePlayer->id,
            'status' => 'inactive',
        ]);

        // Walk through all upper-bracket rounds
        $this->reportAllRoundsToCompletion($tournament, $organizer);

        $this->completeTournament($tournament, $organizer);

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'completed',
        ]);

        // Inactive player record preserved
        $this->assertDatabaseHas('tournament_players', [
            'id' => $inactivePlayer->id,
            'status' => 'inactive',
        ]);

        Sanctum::actingAs($organizer);
        $this->getJson("/api/v1/tournaments/{$tournament->id}/standings")->assertOk();
    }

    public function test_double_elimination_bracket_size_50_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(50);

        $tournament = $this->createTournament($organizer, 'double_elimination', 'single_stage');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        $this->assertEquals(64, $data['meta']['bracket_size']);
        $this->assertEquals(17, $data['meta']['rounds_created']); // upper 6 + lower 10 + grand finals 1
        $this->assertEquals(6, $data['meta']['upper_rounds']);
        $this->assertEquals(10, $data['meta']['lower_rounds']);
        $this->assertEquals('double_elimination', $data['meta']['mode']);

        $round1 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 1)
            ->firstOrFail();

        $round1Count = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round1->id)
            ->count();
        $this->assertEquals(32, $round1Count);

        $byeCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->count();
        $this->assertEquals(14, $byeCount);
    }

    public function test_double_elimination_bracket_size_100_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(100);

        $tournament = $this->createTournament($organizer, 'double_elimination', 'single_stage');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        $this->assertEquals(128, $data['meta']['bracket_size']);
        $this->assertEquals(20, $data['meta']['rounds_created']); // upper 7 + lower 12 + grand finals 1
        $this->assertEquals(7, $data['meta']['upper_rounds']);
        $this->assertEquals(12, $data['meta']['lower_rounds']);
        $this->assertEquals('double_elimination', $data['meta']['mode']);

        $round1 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 1)
            ->firstOrFail();

        $round1Count = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round1->id)
            ->count();
        $this->assertEquals(64, $round1Count);

        $byeCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->count();
        $this->assertEquals(28, $byeCount);
    }
}
