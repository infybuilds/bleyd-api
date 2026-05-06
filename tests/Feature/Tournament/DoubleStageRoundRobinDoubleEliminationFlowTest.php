<?php

namespace Tests\Feature\Tournament;

use Laravel\Sanctum\Sanctum;

/**
 * Double-stage: Round Robin group stage → Double Elimination finals.
 */
class DoubleStageRoundRobinDoubleEliminationFlowTest extends TournamentFlowTestCase
{
    /**
     * Full flow: 2 groups × 4 players = 8 total. Advance 2 per group → 4 finalists.
     * Group stage: round_robin. Finals: double_elimination.
     */
    public function test_double_stage_round_robin_double_elimination_full_flow_8_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers = $this->createPlayers(8);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'double_elimination',
            groupSize: 4,
            advancePerGroup: 2
        );

        $this->openRegistration($tournament, $organizer);
        $allPlayers = $this->registerPlayers($tournament, $allUsers, $organizer);
        $this->checkInPlayers($tournament, $allPlayers, $organizer);
        $this->closeRegistration($tournament, $organizer);

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'ongoing'])->assertOk();

        $group1Players = array_slice($allPlayers, 0, 4);
        $group2Players = array_slice($allPlayers, 4, 4);

        $this->assignGroupNumbers($tournament, $group1Players, $organizer, 1, 1);
        $this->assignGroupNumbers($tournament, $group2Players, $organizer, 2, 1);

        $group1Round = $this->createGroupStageRoundRobinMatches($tournament, 1, $group1Players);
        $group2Round = $this->createGroupStageRoundRobinMatches($tournament, 2, $group2Players);

        // Mark one player inactive
        $inactivePlayer = $group1Players[3];
        $this->markPlayerInactive($tournament, $inactivePlayer, $organizer);

        $this->reportAllMatchesInRound($tournament, $group1Round, $organizer);
        $this->reportAllMatchesInRound($tournament, $group2Round, $organizer);

        $this->assertDatabaseMissing('tournament_rounds', [
            'tournament_id' => $tournament->id,
            'group_number' => null,
            'bracket_type' => 'double_elimination',
        ]);

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('double_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(4, $finalsData['meta']['bracket_size']);
        $this->assertSame(4, $finalsData['meta']['finalists_count']);

        // Report remaining rounds (finals bracket across upper/lower/grand finals).
        $this->reportAllRoundsToCompletion($tournament, $organizer);

        $this->completeTournament($tournament, $organizer);

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'completed',
        ]);

        $this->assertDatabaseHas('tournament_players', [
            'id' => $inactivePlayer->id,
            'status' => 'inactive',
        ]);

        Sanctum::actingAs($organizer);
        $this->getJson("/api/v1/tournaments/{$tournament->id}/standings")->assertOk();
    }

    /**
     * Structure for 20 players: 4 groups × 5 players, advance 2 → 8 finalists.
     */
    public function test_double_stage_round_robin_double_elimination_structure_20_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers = $this->createPlayers(20);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'double_elimination',
            groupSize: 5,
            advancePerGroup: 2
        );

        $this->openRegistration($tournament, $organizer);
        $allPlayers = $this->registerPlayers($tournament, $allUsers, $organizer);
        $this->checkInPlayers($tournament, $allPlayers, $organizer);
        $this->closeRegistration($tournament, $organizer);

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'ongoing'])->assertOk();

        $groups = array_chunk($allPlayers, 5);

        foreach ($groups as $groupIndex => $groupPlayers) {
            $groupNumber = $groupIndex + 1;
            $this->assignGroupNumbers($tournament, $groupPlayers, $organizer, $groupNumber, 1);
            $round = $this->createGroupStageRoundRobinMatches($tournament, $groupNumber, $groupPlayers);
            $this->reportAllMatchesInRound($tournament, $round, $organizer);
        }

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('double_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(8, $finalsData['meta']['finalists_count']);
        $this->assertSame(8, $finalsData['meta']['bracket_size']);
    }

    /**
     * Structure for 50 players: 5 groups × 10 players, advance 2 → 10 finalists.
     */
    public function test_double_stage_round_robin_double_elimination_structure_50_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers = $this->createPlayers(50);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'double_elimination',
            groupSize: 10,
            advancePerGroup: 2
        );

        $this->openRegistration($tournament, $organizer);
        $allPlayers = $this->registerPlayers($tournament, $allUsers, $organizer);
        $this->checkInPlayers($tournament, $allPlayers, $organizer);
        $this->closeRegistration($tournament, $organizer);

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'ongoing'])->assertOk();

        $groups = array_chunk($allPlayers, 10);

        foreach ($groups as $groupIndex => $groupPlayers) {
            $groupNumber = $groupIndex + 1;
            $this->assignGroupNumbers($tournament, $groupPlayers, $organizer, $groupNumber, 1);
            $round = $this->createGroupStageRoundRobinMatches($tournament, $groupNumber, $groupPlayers);
            $this->reportAllMatchesInRound($tournament, $round, $organizer);
        }

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('double_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(10, $finalsData['meta']['finalists_count']);
        $this->assertSame(16, $finalsData['meta']['bracket_size']);
    }

    /**
     * Structure for 100 players: 10 groups × 10 players, advance 2 → 20 finalists.
     */
    public function test_double_stage_round_robin_double_elimination_structure_100_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers = $this->createPlayers(100);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'double_elimination',
            groupSize: 10,
            advancePerGroup: 2
        );

        $this->openRegistration($tournament, $organizer);
        $allPlayers = $this->registerPlayers($tournament, $allUsers, $organizer);
        $this->checkInPlayers($tournament, $allPlayers, $organizer);
        $this->closeRegistration($tournament, $organizer);

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'ongoing'])->assertOk();

        $groups = array_chunk($allPlayers, 10);

        foreach ($groups as $groupIndex => $groupPlayers) {
            $groupNumber = $groupIndex + 1;
            $this->assignGroupNumbers($tournament, $groupPlayers, $organizer, $groupNumber, 1);
            $round = $this->createGroupStageRoundRobinMatches($tournament, $groupNumber, $groupPlayers);
            $this->reportAllMatchesInRound($tournament, $round, $organizer);
        }

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('double_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(20, $finalsData['meta']['finalists_count']);
        $this->assertSame(32, $finalsData['meta']['bracket_size']);
    }
}
