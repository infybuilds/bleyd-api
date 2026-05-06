<?php

namespace Tests\Feature\Tournament;

use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use Laravel\Sanctum\Sanctum;

class DoubleStageRoundRobinGroupGenerationTest extends TournamentFlowTestCase
{
    public function test_three_player_groups_generate_group_local_round_robin_rounds_before_finals(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(6);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'single_elimination',
            groupSize: 3,
            advancePerGroup: 1,
            extra: ['round_robin_rounds_per_opponent' => 1]
        );
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        $this->assertSame('double_stage', $data['meta']['mode']);
        $this->assertSame('round_robin', $data['meta']['group_stage_format']);
        $this->assertSame(6, $data['meta']['rounds_created']);
        $this->assertSame(6, $data['meta']['matches_created']);

        foreach ([1, 2] as $groupNumber) {
            $rounds = TournamentRound::query()
                ->where('tournament_id', $tournament->id)
                ->where('group_number', $groupNumber)
                ->where('bracket_type', 'round_robin')
                ->orderBy('round_number')
                ->get();

            $this->assertSame([1, 2, 3], $rounds->pluck('round_number')->map(static fn (mixed $value): int => (int) $value)->all());
            $this->assertTrue($rounds->every(static function (TournamentRound $round): bool {
                return $round->matches()->count() === 1;
            }));
        }

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/double-stage/generate-finals")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('group_stage');

        $this->reportAllRoundsToCompletion($tournament, $organizer);

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('single_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(2, $finalsData['meta']['finalists_count']);
    }

    public function test_rounds_per_opponent_repeats_group_round_robin_schedule(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(8);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'double_elimination',
            groupSize: 4,
            advancePerGroup: 2,
            extra: ['round_robin_rounds_per_opponent' => 2]
        );
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        $this->assertSame(12, $data['meta']['rounds_created']);
        $this->assertSame(24, $data['meta']['matches_created']);

        foreach ([1, 2] as $groupNumber) {
            $roundIds = TournamentRound::query()
                ->where('tournament_id', $tournament->id)
                ->where('group_number', $groupNumber)
                ->where('bracket_type', 'round_robin')
                ->orderBy('round_number')
                ->pluck('id');

            $this->assertCount(6, $roundIds);

            $matchCounts = TournamentMatch::query()
                ->whereIn('round_id', $roundIds)
                ->selectRaw('round_id, count(*) as aggregate')
                ->groupBy('round_id')
                ->pluck('aggregate')
                ->map(static fn (mixed $value): int => (int) $value)
                ->all();

            $this->assertSame([2, 2, 2, 2, 2, 2], $matchCounts);
        }

        $this->reportAllRoundsToCompletion($tournament, $organizer);

        $finalsData = $this->generateDoubleStageFinals($tournament, $organizer);

        $this->assertSame('double_elimination', $finalsData['meta']['finals_bracket_type']);
        $this->assertSame(4, $finalsData['meta']['finalists_count']);
    }
}
