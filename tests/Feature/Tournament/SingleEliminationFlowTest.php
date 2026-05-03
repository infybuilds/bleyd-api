<?php

namespace Tests\Feature\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use Laravel\Sanctum\Sanctum;

class SingleEliminationFlowTest extends TournamentFlowTestCase
{
    public function test_single_elimination_full_flow_20_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(20);

        $tournament = $this->createTournament($organizer, 'single_elimination');

        $this->openRegistration($tournament, $organizer);

        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);

        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        // Bracket size assertions
        $this->assertEquals(32, $data['meta']['bracket_size']);
        $this->assertEquals(5, $data['meta']['rounds_created']);

        // Tournament is now ongoing
        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'ongoing',
        ]);

        // Round 1 should have 16 matches (bracketSize / 2)
        $round1 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 1)
            ->firstOrFail();

        $round1MatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round1->id)
            ->count();

        $this->assertEquals(16, $round1MatchCount);

        // 32 - 20 = 12 byes
        $byeCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->count();

        $this->assertEquals(12, $byeCount);

        // Mark player 0 as inactive
        $inactivePlayer = $players[0];
        $this->markPlayerInactive($tournament, $inactivePlayer, $organizer);

        $this->assertDatabaseHas('tournament_players', [
            'id' => $inactivePlayer->id,
            'status' => 'inactive',
        ]);

        // Walk through all rounds
        $this->reportAllRoundsToCompletion($tournament, $organizer);

        // Complete the tournament
        $this->completeTournament($tournament, $organizer);

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'completed',
        ]);

        // Inactive player record still exists with status inactive (score/history preserved)
        $this->assertDatabaseHas('tournament_players', [
            'id' => $inactivePlayer->id,
            'status' => 'inactive',
        ]);

        Sanctum::actingAs($organizer);
        $this->getJson("/api/v1/tournaments/{$tournament->id}/standings")->assertOk();
    }

    public function test_single_elimination_bracket_size_50_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(50);

        $tournament = $this->createTournament($organizer, 'single_elimination');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        // 50 players → bracket size 64, 6 rounds
        $this->assertEquals(64, $data['meta']['bracket_size']);
        $this->assertEquals(6, $data['meta']['rounds_created']);

        // Round 1 should have 32 matches
        $round1 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 1)
            ->firstOrFail();

        $round1MatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round1->id)
            ->count();

        $this->assertEquals(32, $round1MatchCount);

        // 64 - 50 = 14 byes
        $byeCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->count();

        $this->assertEquals(14, $byeCount);

        // Tournament is ongoing
        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'ongoing',
        ]);
    }

    public function test_single_elimination_bracket_size_100_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(100);

        $tournament = $this->createTournament($organizer, 'single_elimination');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        // 100 players → bracket size 128, 7 rounds
        $this->assertEquals(128, $data['meta']['bracket_size']);
        $this->assertEquals(7, $data['meta']['rounds_created']);

        // Round 1: 64 matches
        $round1 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 1)
            ->firstOrFail();

        $round1MatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round1->id)
            ->count();

        $this->assertEquals(64, $round1MatchCount);

        // 128 - 100 = 28 byes
        $byeCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->count();

        $this->assertEquals(28, $byeCount);

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'ongoing',
        ]);
    }

    public function test_first_round_byes_advance_winners_to_next_round(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(6);

        $tournament = $this->createTournament($organizer, 'single_elimination');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        // 6 players → bracket size 8, 3 rounds (QF/SF/F)
        $this->assertEquals(8, $data['meta']['bracket_size']);
        $this->assertEquals(3, $data['meta']['rounds_created']);

        // 8 - 6 = 2 byes in round 1
        $byeCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->count();

        $this->assertEquals(2, $byeCount, 'Expected 2 first-round BYE matches.');

        // Round 2 (semifinals) should already have the two BYE-advance winners
        // populated as participants — one slot per semifinal that paired with a BYE.
        $round2 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 2)
            ->firstOrFail();

        $round2Matches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round2->id)
            ->orderBy('match_number')
            ->get();

        $this->assertCount(2, $round2Matches);

        $populatedSlots = 0;
        foreach ($round2Matches as $match) {
            if ($match->participant1_id !== null) {
                $populatedSlots++;
            }
            if ($match->participant2_id !== null) {
                $populatedSlots++;
            }
        }

        $this->assertEquals(
            2,
            $populatedSlots,
            'Each first-round BYE winner must auto-advance into a semifinal slot.'
        );
    }
}
