<?php

namespace Tests\Feature\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use Laravel\Sanctum\Sanctum;

class RoundRobinFlowTest extends TournamentFlowTestCase
{
    /**
     * Full end-to-end flow with 8 players (28 non-bye matches, 7 rounds).
     * Chosen to keep test runtime reasonable while still exercising the full flow.
     */
    public function test_round_robin_full_flow_8_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users     = $this->createPlayers(8);

        $tournament = $this->createTournament($organizer, 'round_robin');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        $this->assertDatabaseHas('tournaments', [
            'id'     => $tournament->id,
            'status' => 'ongoing',
        ]);

        // 8 players, 1 round per opponent → 7 rounds (N-1 for even N)
        $this->assertEquals(7, $data['meta']['rounds_created']);

        // Total matches = 8 * (8-1) / 2 = 28 (no byes for even player count)
        $totalMatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->count();
        $this->assertEquals(28, $totalMatchCount);

        $nonByeMatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', false)
            ->count();
        $this->assertEquals(28, $nonByeMatchCount);

        // Mark one player inactive
        $inactivePlayer = $players[0];
        $this->markPlayerInactive($tournament, $inactivePlayer, $organizer);

        $this->assertDatabaseHas('tournament_players', [
            'id'     => $inactivePlayer->id,
            'status' => 'inactive',
        ]);

        // Report all non-bye pending matches round by round
        $this->reportAllRoundsToCompletion($tournament, $organizer);

        // Complete the tournament
        $this->completeTournament($tournament, $organizer);

        $this->assertDatabaseHas('tournaments', [
            'id'     => $tournament->id,
            'status' => 'completed',
        ]);

        // Inactive player record still preserved
        $this->assertDatabaseHas('tournament_players', [
            'id'     => $inactivePlayer->id,
            'status' => 'inactive',
        ]);

        // Standings endpoint works for round_robin
        Sanctum::actingAs($organizer);
        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings");
        $response->assertOk();

        $standingsData = $response->json('data');
        $this->assertEquals('round_robin', $standingsData['mode']);
        $this->assertNotEmpty($standingsData['standings']);

        // Standings sorted by pts descending (each entry has a pts field)
        $pts = array_column($standingsData['standings'], 'pts');
        $sorted = $pts;
        rsort($sorted);
        $this->assertEquals($sorted, $pts);
    }

    public function test_round_robin_match_count_20_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users     = $this->createPlayers(20);

        $tournament = $this->createTournament($organizer, 'round_robin');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        // 20 even players → 19 rounds
        $this->assertEquals(19, $data['meta']['rounds_created']);

        // Total matches = 20 * 19 / 2 = 190
        $totalMatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', false)
            ->count();
        $this->assertEquals(190, $totalMatchCount);

        // No byes for even player count
        $byeCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->count();
        $this->assertEquals(0, $byeCount);
    }

    public function test_round_robin_match_count_50_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users     = $this->createPlayers(50);

        $tournament = $this->createTournament($organizer, 'round_robin');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        // 50 even players → 49 rounds
        $this->assertEquals(49, $data['meta']['rounds_created']);

        // Total matches = 50 * 49 / 2 = 1225
        $totalMatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', false)
            ->count();
        $this->assertEquals(1225, $totalMatchCount);

        $byeCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->count();
        $this->assertEquals(0, $byeCount);
    }

    public function test_round_robin_match_count_100_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users     = $this->createPlayers(100);

        $tournament = $this->createTournament($organizer, 'round_robin');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        // 100 even players → 99 rounds
        $this->assertEquals(99, $data['meta']['rounds_created']);

        // Total matches = 100 * 99 / 2 = 4950
        $totalMatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', false)
            ->count();
        $this->assertEquals(4950, $totalMatchCount);

        $byeCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_bye', true)
            ->count();
        $this->assertEquals(0, $byeCount);
    }
}
