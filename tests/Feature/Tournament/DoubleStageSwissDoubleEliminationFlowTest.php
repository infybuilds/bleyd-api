<?php

namespace Tests\Feature\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use Laravel\Sanctum\Sanctum;

/**
 * Double-stage: Swiss group stage → Double Elimination finals.
 */
class DoubleStageSwissDoubleEliminationFlowTest extends TournamentFlowTestCase
{
    /**
     * Full flow: 2 groups × 4 players = 8 total. Advance 2 per group → 4 finalists.
     * Group stage: swiss. Finals: double_elimination.
     */
    public function test_double_stage_swiss_double_elimination_full_flow_8_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers  = $this->createPlayers(8);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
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

        $group1Round = $this->createGroupStageSwissRound($tournament, 1, $group1Players);
        $group2Round = $this->createGroupStageSwissRound($tournament, 2, $group2Players);

        $this->assertEquals('swiss', $group1Round->bracket_type);
        $this->assertEquals(1, $group1Round->group_number);
        $this->assertEquals('swiss', $group2Round->bracket_type);
        $this->assertEquals(2, $group2Round->group_number);

        // Mark one player inactive
        $inactivePlayer = $group1Players[3];
        $this->markPlayerInactive($tournament, $inactivePlayer, $organizer);

        $this->reportAllMatchesInRound($tournament, $group1Round, $organizer);
        $this->reportAllMatchesInRound($tournament, $group2Round, $organizer);

        // Generate finals (double_elimination)
        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertEquals('double_elimination', $finalsData['round']['bracket_type']);
        $this->assertGreaterThanOrEqual(1, $finalsData['meta']['pairings_count']);

        $finalsRound = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->where('bracket_type', 'double_elimination')
            ->firstOrFail();

        $this->assertNotNull($finalsRound);

        $this->reportAllMatchesInRound($tournament, $finalsRound, $organizer);

        $this->completeTournament($tournament, $organizer);

        $this->assertDatabaseHas('tournaments', [
            'id'     => $tournament->id,
            'status' => 'completed',
        ]);

        $this->assertDatabaseHas('tournament_players', [
            'id'     => $inactivePlayer->id,
            'status' => 'inactive',
        ]);

        // double_elimination format → standings 422
        Sanctum::actingAs($organizer);
        $this->getJson("/api/v1/tournaments/{$tournament->id}/standings")
            ->assertUnprocessable();
    }

    /**
     * Structure for 20 players: 4 groups × 5 players, advance 2 → 8 finalists.
     */
    public function test_double_stage_swiss_double_elimination_structure_20_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers  = $this->createPlayers(20);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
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
            $round = $this->createGroupStageSwissRound($tournament, $groupNumber, $groupPlayers);
            $this->reportAllMatchesInRound($tournament, $round, $organizer);
        }

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertEquals('double_elimination', $finalsData['round']['bracket_type']);
        $this->assertEquals(8, $finalsData['meta']['finalists_count']);
        $this->assertEquals(4, $finalsData['meta']['pairings_count']);
    }

    /**
     * Structure for 50 players: 5 groups × 10 players, advance 2 → 10 finalists.
     */
    public function test_double_stage_swiss_double_elimination_structure_50_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers  = $this->createPlayers(50);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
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
            $round = $this->createGroupStageSwissRound($tournament, $groupNumber, $groupPlayers);
            $this->reportAllMatchesInRound($tournament, $round, $organizer);
        }

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertEquals('double_elimination', $finalsData['round']['bracket_type']);
        $this->assertEquals(10, $finalsData['meta']['finalists_count']);
        $this->assertEquals(5, $finalsData['meta']['pairings_count']);
    }

    /**
     * Structure for 100 players: 10 groups × 10 players, advance 2 → 20 finalists.
     */
    public function test_double_stage_swiss_double_elimination_structure_100_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers  = $this->createPlayers(100);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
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
            $round = $this->createGroupStageSwissRound($tournament, $groupNumber, $groupPlayers);
            $this->reportAllMatchesInRound($tournament, $round, $organizer);
        }

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertEquals('double_elimination', $finalsData['round']['bracket_type']);
        $this->assertEquals(20, $finalsData['meta']['finalists_count']);
        $this->assertEquals(10, $finalsData['meta']['pairings_count']);
    }
}
