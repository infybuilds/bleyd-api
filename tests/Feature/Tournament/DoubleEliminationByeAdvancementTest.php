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
