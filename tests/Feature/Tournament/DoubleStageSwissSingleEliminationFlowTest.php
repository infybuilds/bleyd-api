<?php

namespace Tests\Feature\Tournament;

use Laravel\Sanctum\Sanctum;

/**
 * Double-stage: Swiss group stage → Single Elimination finals.
 *
 * Flow tests create round 1 per group directly, then rely on the auto-advance
 * match-report path to generate additional Swiss rounds up to the configured
 * local round limit for each group.
 */
class DoubleStageSwissSingleEliminationFlowTest extends TournamentFlowTestCase
{
    /**
     * Full flow: 2 groups × 4 players = 8 total. Advance 2 per group → 4 finalists.
     */
    public function test_double_stage_swiss_single_elimination_full_flow_8_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers = $this->createPlayers(8);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
            finalsFormatName: 'single_elimination',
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

        $this->playDoubleStageSwissGroupStageUntilLimit(
            $tournament,
            [1 => $group1Players, 2 => $group2Players],
            $organizer
        );

        $this->assertDatabaseMissing('tournament_rounds', [
            'tournament_id' => $tournament->id,
            'group_number' => null,
            'bracket_type' => 'single_elimination',
        ]);

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('single_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(4, $finalsData['meta']['bracket_size']);
        $this->assertSame(4, $finalsData['meta']['finalists_count']);
        $this->assertNotEmpty($finalsData['rounds']);

        $this->reportAllRoundsToCompletion($tournament, $organizer);

        $this->completeTournament($tournament, $organizer);

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'completed',
        ]);

        Sanctum::actingAs($organizer);
        $this->getJson("/api/v1/tournaments/{$tournament->id}/standings")->assertOk();
    }

    /**
     * Structure for 20 players: 4 groups × 5 players, advance 2 → 8 finalists.
     */
    public function test_double_stage_swiss_single_elimination_structure_20_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers = $this->createPlayers(20);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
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

        $groupsPlayers = [];
        foreach (array_chunk($allPlayers, 5) as $groupIndex => $groupPlayers) {
            $groupNumber = $groupIndex + 1;
            $this->assignGroupNumbers($tournament, $groupPlayers, $organizer, $groupNumber, 1);
            $groupsPlayers[$groupNumber] = $groupPlayers;
        }

        $this->playDoubleStageSwissGroupStageUntilLimit($tournament, $groupsPlayers, $organizer);

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('single_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(8, $finalsData['meta']['finalists_count']);
        $this->assertSame(8, $finalsData['meta']['bracket_size']);
    }

    public function test_double_stage_swiss_single_elimination_honors_extended_group_round_limit(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers = $this->createPlayers(8);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
            finalsFormatName: 'single_elimination',
            groupSize: 4,
            advancePerGroup: 2
        );

        $this->openRegistration($tournament, $organizer);
        $allPlayers = $this->registerPlayers($tournament, $allUsers, $organizer);
        $this->checkInPlayers($tournament, $allPlayers, $organizer);
        $this->closeRegistration($tournament, $organizer);

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'ongoing'])->assertOk();
        $this->patchJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/settings", [
            'total_rounds' => 3,
        ])->assertOk()
            ->assertJsonPath('data.swiss_settings.total_rounds', 3);

        $group1Players = array_slice($allPlayers, 0, 4);
        $group2Players = array_slice($allPlayers, 4, 4);

        $this->assignGroupNumbers($tournament, $group1Players, $organizer, 1, 1);
        $this->assignGroupNumbers($tournament, $group2Players, $organizer, 2, 1);

        $this->playDoubleStageSwissGroupStageUntilLimit(
            $tournament,
            [1 => $group1Players, 2 => $group2Players],
            $organizer
        );

        $roundCountsByGroup = \App\Models\TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotNull('group_number')
            ->where('bracket_type', 'swiss')
            ->selectRaw('group_number, COUNT(*) as rounds_count')
            ->groupBy('group_number')
            ->orderBy('group_number')
            ->pluck('rounds_count', 'group_number')
            ->map(static fn (mixed $count): int => (int) $count)
            ->all();

        $this->assertSame([1 => 3, 2 => 3], $roundCountsByGroup);

        $this->assertDatabaseMissing('tournament_rounds', [
            'tournament_id' => $tournament->id,
            'group_number' => null,
            'bracket_type' => 'single_elimination',
        ]);

        $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertDatabaseHas('tournament_rounds', [
            'tournament_id' => $tournament->id,
            'group_number' => null,
            'bracket_type' => 'single_elimination',
        ]);
    }

    public function test_double_stage_swiss_single_elimination_uses_rematches_to_honor_extended_limit_for_small_groups(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers = $this->createPlayers(7);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
            finalsFormatName: 'single_elimination',
            groupSize: 4,
            advancePerGroup: 1
        );

        $this->openRegistration($tournament, $organizer);
        $allPlayers = $this->registerPlayers($tournament, $allUsers, $organizer);
        $this->checkInPlayers($tournament, $allPlayers, $organizer);
        $this->closeRegistration($tournament, $organizer);

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'ongoing'])->assertOk();
        $this->patchJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/settings", [
            'total_rounds' => 4,
        ])->assertOk()
            ->assertJsonPath('data.swiss_settings.total_rounds', 4);

        $group1Players = array_slice($allPlayers, 0, 3);
        $group2Players = array_slice($allPlayers, 3, 4);

        $this->assignGroupNumbers($tournament, $group1Players, $organizer, 1, 1);
        $this->assignGroupNumbers($tournament, $group2Players, $organizer, 2, 1);

        $this->playDoubleStageSwissGroupStageUntilLimit(
            $tournament,
            [1 => $group1Players, 2 => $group2Players],
            $organizer
        );

        $roundCountsByGroup = \App\Models\TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotNull('group_number')
            ->where('bracket_type', 'swiss')
            ->selectRaw('group_number, COUNT(*) as rounds_count')
            ->groupBy('group_number')
            ->orderBy('group_number')
            ->pluck('rounds_count', 'group_number')
            ->map(static fn (mixed $count): int => (int) $count)
            ->all();

        $this->assertSame([1 => 4, 2 => 4], $roundCountsByGroup);

        $group1MatchPairs = \App\Models\TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->whereHas('round', function ($query): void {
                $query->where('group_number', 1)
                    ->where('bracket_type', 'swiss');
            })
            ->get()
            ->map(static function (\App\Models\TournamentMatch $match): string {
                $ids = [(int) $match->participant1_id, (int) $match->participant2_id];
                sort($ids);

                return "{$ids[0]}:{$ids[1]}";
            });

        $this->assertGreaterThan($group1MatchPairs->unique()->count(), $group1MatchPairs->count());

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('single_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(2, $finalsData['meta']['finalists_count']);
        $this->assertSame(2, $finalsData['meta']['bracket_size']);
    }

    /**
     * Structure for 50 players: 5 groups × 10 players, advance 2 → 10 finalists.
     */
    public function test_double_stage_swiss_single_elimination_structure_50_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers = $this->createPlayers(50);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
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

        $groupsPlayers = [];
        foreach (array_chunk($allPlayers, 10) as $groupIndex => $groupPlayers) {
            $groupNumber = $groupIndex + 1;
            $this->assignGroupNumbers($tournament, $groupPlayers, $organizer, $groupNumber, 1);
            $groupsPlayers[$groupNumber] = $groupPlayers;
        }

        $this->playDoubleStageSwissGroupStageUntilLimit($tournament, $groupsPlayers, $organizer);

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('single_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(10, $finalsData['meta']['finalists_count']);
        $this->assertSame(16, $finalsData['meta']['bracket_size']);
    }

    /**
     * Structure for 100 players: 10 groups × 10 players, advance 2 → 20 finalists.
     */
    public function test_double_stage_swiss_single_elimination_structure_100_players(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $allUsers = $this->createPlayers(100);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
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

        $groupsPlayers = [];
        foreach (array_chunk($allPlayers, 10) as $groupIndex => $groupPlayers) {
            $groupNumber = $groupIndex + 1;
            $this->assignGroupNumbers($tournament, $groupPlayers, $organizer, $groupNumber, 1);
            $groupsPlayers[$groupNumber] = $groupPlayers;
        }

        $this->playDoubleStageSwissGroupStageUntilLimit($tournament, $groupsPlayers, $organizer);

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('single_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(20, $finalsData['meta']['finalists_count']);
        $this->assertSame(32, $finalsData['meta']['bracket_size']);
    }
}
