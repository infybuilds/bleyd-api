<?php

namespace Tests\Feature\Api\V1;

use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Tournament\TournamentFlowTestCase;

class TournamentDoubleStageSwissStandingsIndependenceTest extends TournamentFlowTestCase
{
    public function test_double_stage_swiss_group_standings_are_scoped_per_group(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(6);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'swiss',
            finalsFormatName: 'double_elimination',
            groupSize: 3,
            advancePerGroup: 1
        );
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $this->startTournament($tournament, $organizer);

        $groupOneMatch = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereHas('round', static function ($query): void {
                $query->where('group_number', 1)
                    ->where('bracket_type', 'swiss');
            })
            ->where('is_bye', false)
            ->firstOrFail();

        $groupTwoMatch = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereHas('round', static function ($query): void {
                $query->where('group_number', 2)
                    ->where('bracket_type', 'swiss');
            })
            ->where('is_bye', false)
            ->firstOrFail();

        $this->reportMatch($tournament, $groupOneMatch, $organizer, 'p1');
        $this->reportMatch($tournament, $groupTwoMatch, $organizer, 'p2');

        Sanctum::actingAs($organizer);
        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings");
        $response->assertOk()
            ->assertJsonPath('data.mode', 'double_stage')
            ->assertJsonPath('data.group_stage.mode', 'swiss')
            ->assertJsonCount(2, 'data.group_stage.groups');

        $groups = collect($response->json('data.group_stage.groups'))->keyBy('group_number');

        $groupOneParticipantIds = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('group_number', 1)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $groupTwoParticipantIds = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('group_number', 2)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $responseGroupOneIds = collect($groups[1]['standings'])
            ->pluck('participant_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        $responseGroupTwoIds = collect($groups[2]['standings'])
            ->pluck('participant_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $this->assertEqualsCanonicalizing($groupOneParticipantIds, $responseGroupOneIds);
        $this->assertEqualsCanonicalizing($groupTwoParticipantIds, $responseGroupTwoIds);
        $this->assertEmpty(array_intersect($responseGroupOneIds, $responseGroupTwoIds));

        $groupOneWinnerRow = collect($groups[1]['standings'])->firstWhere('participant_id', $groupOneMatch->participant1_id);
        $groupTwoWinnerRow = collect($groups[2]['standings'])->firstWhere('participant_id', $groupTwoMatch->participant2_id);

        $this->assertSame(1, (int) $groupOneWinnerRow['wins']);
        $this->assertSame(1, (int) $groupTwoWinnerRow['wins']);
    }
}
