<?php

namespace Tests\Feature\Tournament;

use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use Laravel\Sanctum\Sanctum;

class CompleteTournamentTest extends TournamentFlowTestCase
{
    public function test_organizer_cannot_end_tournament_with_pending_matches(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(4);

        $tournament = $this->createTournament($organizer, 'single_elimination');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/end")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('matches');

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'ongoing',
        ]);
    }

    public function test_swiss_extension_blocks_completion_until_extended_rounds_are_scored(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(5);

        $tournament = $this->createTournament($organizer, 'swiss');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        $this->reportAllRoundsToCompletion($tournament, $organizer);

        $this->assertSame(3, TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->where('bracket_type', 'swiss')
            ->count());

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/settings", [
            'total_rounds' => 5,
        ])
            ->assertOk()
            ->assertJsonPath('data.swiss_settings.total_rounds', 5);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/end")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rounds');

        $this->generateSwissNextRound($tournament, $organizer);
        $this->reportAllRoundsToCompletion($tournament, $organizer);

        $this->assertSame(5, TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->where('bracket_type', 'swiss')
            ->count());

        $this->completeTournament($tournament, $organizer);
    }

    public function test_swiss_extended_beyond_unique_pairings_can_complete_with_rematch_fallback(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(4);

        $tournament = $this->createTournament($organizer, 'swiss');
        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/settings", [
            'total_rounds' => 4,
        ])
            ->assertOk()
            ->assertJsonPath('data.swiss_settings.total_rounds', 4);

        $this->reportAllRoundsToCompletion($tournament, $organizer);

        $this->assertSame(4, TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->where('bracket_type', 'swiss')
            ->count());

        $allPairKeys = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->whereHas('round', function ($query): void {
                $query->whereNull('group_number')
                    ->where('bracket_type', 'swiss');
            })
            ->get()
            ->map(static function (TournamentMatch $match): string {
                $ids = [(int) $match->participant1_id, (int) $match->participant2_id];
                sort($ids);

                return "{$ids[0]}:{$ids[1]}";
            });

        $this->assertGreaterThan($allPairKeys->unique()->count(), $allPairKeys->count());

        $this->completeTournament($tournament, $organizer);
    }

    public function test_double_stage_cannot_end_before_finals_are_generated(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(4);

        $tournament = $this->createDoubleStageTournament(
            organizer: $organizer,
            groupFormatName: 'round_robin',
            finalsFormatName: 'single_elimination',
            groupSize: 2,
            advancePerGroup: 1
        );

        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'ongoing'])
            ->assertOk();

        $group1Players = array_slice($players, 0, 2);
        $group2Players = array_slice($players, 2, 2);
        $this->assignGroupNumbers($tournament, $group1Players, $organizer, 1, 1);
        $this->assignGroupNumbers($tournament, $group2Players, $organizer, 2, 1);

        $group1Round = $this->createGroupStageRoundRobinMatches($tournament, 1, $group1Players);
        $group2Round = $this->createGroupStageRoundRobinMatches($tournament, 2, $group2Players);

        TournamentMatch::query()
            ->whereIn('round_id', [$group1Round->id, $group2Round->id])
            ->get()
            ->each(function (TournamentMatch $match): void {
                $match->update([
                    'result' => 'p1',
                    'winner_player_id' => $match->participant1_id,
                    'participant1_score' => 2,
                    'participant2_score' => 1,
                    'status' => 'completed',
                    'finished_at' => now(),
                ]);
            });

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/end")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('finals');
    }
}
