<?php

namespace Tests\Feature\Tournament;

use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

class DoubleEliminationByeAdvancementTest extends TournamentFlowTestCase
{
    public function test_six_player_double_elimination_bye_losers_skip_empty_lower_round_slots(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(6);

        $tournament = $this->createTournament($organizer, 'double_elimination', 'single_stage');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        $this->assertSame(8, $data['meta']['bracket_size']);
        $this->assertSame(4, $data['meta']['lower_rounds']);

        $upperRoundOne = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('bracket', 'upper')
            ->where('round_number', 1)
            ->firstOrFail();

        $this->assertSame(2, TournamentMatch::query()
            ->where('round_id', $upperRoundOne->id)
            ->where('is_bye', true)
            ->count());

        $upperRoundOnePlayableMatches = TournamentMatch::query()
            ->where('round_id', $upperRoundOne->id)
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('match_number')
            ->get();

        foreach ($upperRoundOnePlayableMatches as $match) {
            $this->reportMatch($tournament, $match, $organizer, 'p1');
        }

        $lowerRounds = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('bracket', 'lower')
            ->orderBy('round_number')
            ->get();

        $this->assertCount(4, $lowerRounds);

        $lowerRoundOneParticipantSlots = TournamentMatch::query()
            ->where('round_id', $lowerRounds[0]->id)
            ->get(['participant1_id', 'participant2_id'])
            ->flatMap(static fn (TournamentMatch $match): array => array_values(array_filter([
                $match->participant1_id,
                $match->participant2_id,
            ])))
            ->count();

        $this->assertSame(0, $lowerRoundOneParticipantSlots);

        $lowerRoundTwoParticipantSlots = TournamentMatch::query()
            ->where('round_id', $lowerRounds[1]->id)
            ->get(['participant1_id', 'participant2_id'])
            ->flatMap(static fn (TournamentMatch $match): array => array_values(array_filter([
                $match->participant1_id,
                $match->participant2_id,
            ])))
            ->count();

        $this->assertSame(2, $lowerRoundTwoParticipantSlots);

        $this->reportAllRoundsToCompletion($tournament, $organizer);
        $this->completeTournament($tournament, $organizer);

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'completed',
        ]);

        Sanctum::actingAs($organizer);
        $this->getJson("/api/v1/tournaments/{$tournament->id}/standings")
            ->assertOk()
            ->assertJsonPath('data.mode', 'double_elimination');
    }

    public function test_upper_round_losers_cross_drop_to_avoid_immediate_lower_bracket_rematch(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(5);

        $tournament = $this->createTournament($organizer, 'double_elimination', 'single_stage');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        $this->assertSame(8, $data['meta']['bracket_size']);

        $upperRounds = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('bracket', 'upper')
            ->where('bracket_type', 'double_elimination')
            ->where('group_name', 'Winners Bracket')
            ->orderBy('round_number')
            ->get();

        $this->assertCount(3, $upperRounds);

        $upperRoundOneMatchTwo = TournamentMatch::query()
            ->where('round_id', $upperRounds[0]->id)
            ->where('match_number', 2)
            ->firstOrFail();

        $this->assertNotNull($upperRoundOneMatchTwo->participant1_id);
        $this->assertNotNull($upperRoundOneMatchTwo->participant2_id);

        $this->reportMatch($tournament, $upperRoundOneMatchTwo, $organizer, 'p2');

        $firstRoundLoserId = (int) $upperRoundOneMatchTwo->participant1_id;

        $upperRoundTwoMatchOne = TournamentMatch::query()
            ->where('round_id', $upperRounds[1]->id)
            ->where('match_number', 1)
            ->firstOrFail()
            ->refresh();

        $this->assertNotNull($upperRoundTwoMatchOne->participant1_id);
        $this->assertNotNull($upperRoundTwoMatchOne->participant2_id);

        $this->reportMatch($tournament, $upperRoundTwoMatchOne, $organizer, 'p1');

        $upperRoundTwoLoserId = (int) $upperRoundTwoMatchOne->participant2_id;

        $lowerRoundTwo = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('bracket', 'lower')
            ->where('bracket_type', 'double_elimination')
            ->orderBy('round_number')
            ->skip(1)
            ->firstOrFail();

        $lowerRoundTwoMatches = TournamentMatch::query()
            ->where('round_id', $lowerRoundTwo->id)
            ->orderBy('match_number')
            ->get()
            ->keyBy('match_number');

        $matchOneParticipantIds = array_values(array_filter([
            $lowerRoundTwoMatches[1]->participant1_id,
            $lowerRoundTwoMatches[1]->participant2_id,
        ]));
        $matchTwoParticipantIds = array_values(array_filter([
            $lowerRoundTwoMatches[2]->participant1_id,
            $lowerRoundTwoMatches[2]->participant2_id,
        ]));

        $this->assertContains($firstRoundLoserId, $matchOneParticipantIds);
        $this->assertNotContains($upperRoundTwoLoserId, $matchOneParticipantIds);
        $this->assertContains($upperRoundTwoLoserId, $matchTwoParticipantIds);

        foreach ($lowerRoundTwoMatches as $match) {
            $participantIds = array_values(array_filter([
                $match->participant1_id,
                $match->participant2_id,
            ]));

            $this->assertFalse(
                in_array($firstRoundLoserId, $participantIds, true)
                && in_array($upperRoundTwoLoserId, $participantIds, true),
                'Upper round loser was placed into an immediate lower-bracket rematch.'
            );
        }
    }

    #[DataProvider('byeParticipantCounts')]
    public function test_double_elimination_with_first_round_byes_can_complete_for_common_sizes(int $playerCount): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers($playerCount);

        $tournament = $this->createTournament($organizer, 'double_elimination', 'single_stage');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $this->startTournament($tournament, $organizer);
        $this->reportAllRoundsToCompletion($tournament, $organizer);
        $this->completeTournament($tournament, $organizer);

        $this->assertSame(0, $this->countPendingMatches($tournament));
    }

    /**
     * @return array<int, array{0: int}>
     */
    public static function byeParticipantCounts(): array
    {
        return [
            [3],
            [5],
            [6],
            [7],
            [9],
            [10],
            [11],
        ];
    }
}
