<?php

namespace Tests\Feature\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use Laravel\Sanctum\Sanctum;

class SwissFlowTest extends TournamentFlowTestCase
{
    /**
     * Full end-to-end Swiss flow with 8 players.
     * Runs 3 rounds: generate → report → generate → report → generate → report → complete.
     */
    public function test_swiss_full_flow_8_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users     = $this->createPlayers(8);

        $tournament = $this->createTournament($organizer, 'swiss');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        $this->assertDatabaseHas('tournaments', [
            'id'     => $tournament->id,
            'status' => 'ongoing',
        ]);

        // Round 1: 8 players → 4 matches
        $round1 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 1)
            ->firstOrFail();

        $round1MatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round1->id)
            ->where('is_bye', false)
            ->count();

        $this->assertEquals(4, $round1MatchCount);

        // Capture round 1 pairings before reporting
        $round1Pairs = $this->captureRoundPairs($tournament, $round1);

        // Report round 1
        $this->reportAllMatchesInRound($tournament, $round1, $organizer);

        // Generate round 2
        $data2 = $this->generateSwissNextRound($tournament, $organizer);

        $this->assertEquals(2, $data2['round']['round_number']);
        $this->assertEquals('swiss', $data2['round']['bracket_type']);
        $this->assertEquals(4, $data2['meta']['pairings_count']);

        $round2 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 2)
            ->firstOrFail();

        // Assert no rematches: no pair in round 2 appeared in round 1
        $round2Pairs = $this->captureRoundPairs($tournament, $round2);
        foreach ($round2Pairs as $pairKey) {
            $this->assertNotContains($pairKey, $round1Pairs, "Rematch detected in round 2: {$pairKey}");
        }

        // Mark one player inactive after round 2 is generated
        $inactivePlayer = $players[0];
        $this->markPlayerInactive($tournament, $inactivePlayer, $organizer);

        $this->assertDatabaseHas('tournament_players', [
            'id'     => $inactivePlayer->id,
            'status' => 'inactive',
        ]);

        // Report round 2
        $this->reportAllMatchesInRound($tournament, $round2, $organizer);

        // Generate round 3 — inactive player should not appear in new pairings
        $data3 = $this->generateSwissNextRound($tournament, $organizer);
        $this->assertEquals(3, $data3['round']['round_number']);

        $round3 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 3)
            ->firstOrFail();

        // Inactive player should not be in any round 3 match
        $inactiveInRound3 = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round3->id)
            ->where(function ($q) use ($inactivePlayer): void {
                $q->where('participant1_id', $inactivePlayer->id)
                    ->orWhere('participant2_id', $inactivePlayer->id);
            })
            ->where('is_bye', false)
            ->exists();

        $this->assertFalse($inactiveInRound3, 'Inactive player should not be assigned to new matches');

        // Report round 3
        $this->reportAllMatchesInRound($tournament, $round3, $organizer);

        $this->completeTournament($tournament, $organizer);

        $this->assertDatabaseHas('tournaments', [
            'id'     => $tournament->id,
            'status' => 'completed',
        ]);

        // Inactive player record preserved
        $this->assertDatabaseHas('tournament_players', [
            'id'     => $inactivePlayer->id,
            'status' => 'inactive',
        ]);

        // Standings endpoint works for swiss
        Sanctum::actingAs($organizer);
        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings");
        $response->assertOk();

        $standingsData = $response->json('data');
        $this->assertEquals('swiss', $standingsData['mode']);
        $this->assertNotEmpty($standingsData['standings']);

        // Standings sorted by score descending
        $scores = array_column($standingsData['standings'], 'score');
        $sorted = $scores;
        rsort($sorted);
        $this->assertEquals($sorted, $scores);
    }

    public function test_swiss_round_generation_20_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users     = $this->createPlayers(20);

        $tournament = $this->createTournament($organizer, 'swiss');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $this->startTournament($tournament, $organizer);

        $round1 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 1)
            ->firstOrFail();

        // 20 players → 10 matches in round 1
        $round1MatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round1->id)
            ->where('is_bye', false)
            ->count();
        $this->assertEquals(10, $round1MatchCount);

        // Capture pairs before reporting
        $round1Pairs = $this->captureRoundPairs($tournament, $round1);

        // Report round 1
        $this->reportAllMatchesInRound($tournament, $round1, $organizer);

        // Generate round 2
        $data2 = $this->generateSwissNextRound($tournament, $organizer);
        $this->assertEquals(2, $data2['round']['round_number']);
        $this->assertEquals(10, $data2['meta']['pairings_count']);

        $round2 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 2)
            ->firstOrFail();

        // No rematches in round 2
        $round2Pairs = $this->captureRoundPairs($tournament, $round2);
        foreach ($round2Pairs as $pairKey) {
            $this->assertNotContains($pairKey, $round1Pairs, "Rematch detected in round 2: {$pairKey}");
        }
    }

    public function test_swiss_round_generation_50_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users     = $this->createPlayers(50);

        $tournament = $this->createTournament($organizer, 'swiss');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $this->startTournament($tournament, $organizer);

        $round1 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 1)
            ->firstOrFail();

        // 50 players → 25 matches in round 1
        $round1MatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round1->id)
            ->where('is_bye', false)
            ->count();
        $this->assertEquals(25, $round1MatchCount);

        $round1Pairs = $this->captureRoundPairs($tournament, $round1);

        $this->reportAllMatchesInRound($tournament, $round1, $organizer);

        $data2 = $this->generateSwissNextRound($tournament, $organizer);
        $this->assertEquals(2, $data2['round']['round_number']);

        $round2 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 2)
            ->firstOrFail();

        $round2Pairs = $this->captureRoundPairs($tournament, $round2);
        foreach ($round2Pairs as $pairKey) {
            $this->assertNotContains($pairKey, $round1Pairs, "Rematch detected in round 2: {$pairKey}");
        }
    }

    public function test_swiss_round_generation_100_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users     = $this->createPlayers(100);

        $tournament = $this->createTournament($organizer, 'swiss');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $this->startTournament($tournament, $organizer);

        $round1 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 1)
            ->firstOrFail();

        // 100 players → 50 matches in round 1
        $round1MatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round1->id)
            ->where('is_bye', false)
            ->count();
        $this->assertEquals(50, $round1MatchCount);

        $round1Pairs = $this->captureRoundPairs($tournament, $round1);

        $this->reportAllMatchesInRound($tournament, $round1, $organizer);

        $data2 = $this->generateSwissNextRound($tournament, $organizer);
        $this->assertEquals(2, $data2['round']['round_number']);

        $round2 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 2)
            ->firstOrFail();

        $round2Pairs = $this->captureRoundPairs($tournament, $round2);
        foreach ($round2Pairs as $pairKey) {
            $this->assertNotContains($pairKey, $round1Pairs, "Rematch detected in round 2: {$pairKey}");
        }
    }

    /**
     * Capture all non-bye pairings in a round as sorted pair keys.
     *
     * @return string[]
     */
    private function captureRoundPairs(Tournament $tournament, TournamentRound $round): array
    {
        $matches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round->id)
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->get();

        return $matches->map(function (TournamentMatch $m): string {
            $a = (int) $m->participant1_id;
            $b = (int) $m->participant2_id;
            return $a < $b ? "{$a}:{$b}" : "{$b}:{$a}";
        })->all();
    }
}
