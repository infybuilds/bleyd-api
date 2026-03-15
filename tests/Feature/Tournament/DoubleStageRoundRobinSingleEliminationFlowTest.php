<?php

namespace Tests\Feature\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use Laravel\Sanctum\Sanctum;

/**
 * Double-stage: Round Robin group stage → Single Elimination finals.
 *
 * Design note: StartTournamentService does not auto-generate group-stage rounds
 * for double_stage type tournaments. Group stage rounds must be created directly
 * with group_number set. This matches the approach used in TournamentBracketGenerationApiTest.
 */
class DoubleStageRoundRobinSingleEliminationFlowTest extends TournamentFlowTestCase
{
    /**
     * Full flow: 2 groups × 4 players = 8 total. Advance 2 per group → 4 finalists.
     * Group stage: round_robin (6 matches per group = 12 total).
     * Finals: single_elimination (2 first-round matches).
     */
    public function test_double_stage_round_robin_single_elimination_full_flow_8_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers  = $this->createPlayers(8);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'single_elimination',
            groupSize: 4,
            advancePerGroup: 2
        );

        $this->openRegistration($tournament, $organizer);
        $allPlayers = $this->registerPlayers($tournament, $allUsers, $organizer);
        $this->checkInPlayers($tournament, $allPlayers, $organizer);
        $this->closeRegistration($tournament, $organizer);

        // Set tournament to ongoing (skip /start — double-stage group stage is manual)
        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'ongoing'])
            ->assertOk();

        $group1Players = array_slice($allPlayers, 0, 4);
        $group2Players = array_slice($allPlayers, 4, 4);

        // Assign group numbers and ranks
        $this->assignGroupNumbers($tournament, $group1Players, $organizer, 1, 1);
        $this->assignGroupNumbers($tournament, $group2Players, $organizer, 2, 1);

        // Create group stage rounds with all round-robin matches
        $group1Round = $this->createGroupStageRoundRobinMatches($tournament, 1, $group1Players);
        $group2Round = $this->createGroupStageRoundRobinMatches($tournament, 2, $group2Players);

        // Assert group stage structure
        $this->assertNotNull($group1Round->group_number);
        $this->assertEquals(1, $group1Round->group_number);
        $this->assertEquals('round_robin', $group1Round->bracket_type);

        // Each group of 4 has 6 matches (4*3/2)
        $group1MatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $group1Round->id)
            ->count();
        $this->assertEquals(6, $group1MatchCount);

        $group2MatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $group2Round->id)
            ->count();
        $this->assertEquals(6, $group2MatchCount);

        // Mark one player inactive mid-tournament
        $inactivePlayer = $group1Players[3];
        $this->markPlayerInactive($tournament, $inactivePlayer, $organizer);

        // Report group stage matches
        $this->reportAllMatchesInRound($tournament, $group1Round, $organizer);
        $this->reportAllMatchesInRound($tournament, $group2Round, $organizer);

        // Generate finals
        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertEquals('single_elimination', $finalsData['round']['bracket_type']);
        $this->assertEquals(2, $finalsData['meta']['pairings_count']);

        // 4 finalists (advance_per_group = 2, 2 groups)
        // But inactive player is excluded → only 3 active group1 players → 2 advance from group1
        // plus 2 from group2 = 4 total finalists expected if we have 2 active in group1 rank 1&2
        // Assert finals round exists with no group_number
        $finalsRound = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->where('bracket_type', 'single_elimination')
            ->firstOrFail();

        $this->assertNotNull($finalsRound);

        // Finals matches exist
        $finalsMatchCount = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $finalsRound->id)
            ->where('is_bye', false)
            ->count();
        $this->assertGreaterThanOrEqual(1, $finalsMatchCount);

        // Report finals
        $this->reportAllMatchesInRound($tournament, $finalsRound, $organizer);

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

        // Standings not supported for double-stage finals format
        Sanctum::actingAs($organizer);
        $this->getJson("/api/v1/tournaments/{$tournament->id}/standings")
            ->assertUnprocessable();
    }

    /**
     * Structure assertion for 20 players: 4 groups × 5 players, advance 2 per group → 8 finalists.
     */
    public function test_double_stage_round_robin_single_elimination_structure_20_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers  = $this->createPlayers(20);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'single_elimination',
            groupSize: 5,
            advancePerGroup: 2
        );

        $this->openRegistration($tournament, $organizer);
        $allPlayers = $this->registerPlayers($tournament, $allUsers, $organizer);
        $this->checkInPlayers($tournament, $allPlayers, $organizer);
        $this->closeRegistration($tournament, $organizer);

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'ongoing'])->assertOk();

        // 4 groups of 5
        $groups = array_chunk($allPlayers, 5);
        $rounds = [];

        foreach ($groups as $groupIndex => $groupPlayers) {
            $groupNumber = $groupIndex + 1;
            $this->assignGroupNumbers($tournament, $groupPlayers, $organizer, $groupNumber, 1);
            $rounds[] = $this->createGroupStageRoundRobinMatches($tournament, $groupNumber, $groupPlayers);
        }

        // Each group of 5 players: 5*4/2 = 10 matches
        foreach ($rounds as $round) {
            $matchCount = TournamentMatch::query()
                ->where('tournament_id', $tournament->id)
                ->where('round_id', $round->id)
                ->count();
            $this->assertEquals(10, $matchCount);
        }

        // Report all group matches
        foreach ($rounds as $round) {
            $this->reportAllMatchesInRound($tournament, $round, $organizer);
        }

        // Generate finals: 4 groups × 2 advance = 8 finalists
        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertEquals('single_elimination', $finalsData['round']['bracket_type']);
        $this->assertEquals(8, $finalsData['meta']['finalists_count']);
        $this->assertEquals(4, $finalsData['meta']['pairings_count']); // 8 finalists → 4 first-round matches
    }

    /**
     * Structure assertion for 50 players: 5 groups × 10 players, advance 2 → 10 finalists.
     */
    public function test_double_stage_round_robin_single_elimination_structure_50_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers  = $this->createPlayers(50);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'single_elimination',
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

        // 5 groups × 2 advance = 10 finalists
        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertEquals('single_elimination', $finalsData['round']['bracket_type']);
        $this->assertEquals(10, $finalsData['meta']['finalists_count']);
        $this->assertEquals(5, $finalsData['meta']['pairings_count']); // 10 finalists → 5 matches (1 bye)
    }

    /**
     * Structure assertion for 100 players: 10 groups × 10 players, advance 2 → 20 finalists.
     */
    public function test_double_stage_round_robin_single_elimination_structure_100_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers  = $this->createPlayers(100);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'single_elimination',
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

        // 10 groups × 2 advance = 20 finalists
        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertEquals('single_elimination', $finalsData['round']['bracket_type']);
        $this->assertEquals(20, $finalsData['meta']['finalists_count']);
        $this->assertEquals(10, $finalsData['meta']['pairings_count']); // 20 finalists → 10 matches
    }
}
