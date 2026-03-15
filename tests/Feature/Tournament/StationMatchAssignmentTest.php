<?php

namespace Tests\Feature\Tournament;

use App\Models\TournamentMatch;
use App\Models\TournamentStation;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

class StationMatchAssignmentTest extends TournamentFlowTestCase
{
    /**
     * Helper: spin up a started single-elimination tournament with 4 players.
     * Returns [organizer, tournament, first pending non-bye match].
     *
     * @return array{0: \App\Models\User, 1: \App\Models\Tournament, 2: TournamentMatch}
     */
    private function makeStartedTournamentWithMatch(): array
    {
        $organizer = $this->createOrganizerWithGrant();
        $users     = $this->createPlayers(4);
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        $tournament = $tournament->fresh();

        $match = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->firstOrFail();

        return [$organizer, $tournament, $match];
    }

    // -------------------------------------------------------------------------
    // ASSIGN
    // -------------------------------------------------------------------------

    public function test_organizer_can_assign_pending_match_to_station(): void
    {
        [$organizer, $tournament, $match] = $this->makeStartedTournamentWithMatch();

        $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        Sanctum::actingAs($organizer);

        $response = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
            ['station_id' => $station->id]
        );

        $response->assertOk();
        $response->assertJsonPath('data.station_id', $station->id);
        $response->assertJsonPath('data.station.id', $station->id);
        $response->assertJsonPath('data.station.name', $station->name);
    }

    public function test_organizer_can_reassign_match_to_different_station(): void
    {
        [$organizer, $tournament, $match] = $this->makeStartedTournamentWithMatch();

        $station1 = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);
        $station2 = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        Sanctum::actingAs($organizer);

        // First assignment
        $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
            ['station_id' => $station1->id]
        )->assertOk();

        // Reassign to station2
        $response = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
            ['station_id' => $station2->id]
        );

        $response->assertOk();
        $response->assertJsonPath('data.station_id', $station2->id);
        $response->assertJsonPath('data.station.id', $station2->id);
    }

    public function test_organizer_can_unassign_match_from_station(): void
    {
        [$organizer, $tournament, $match] = $this->makeStartedTournamentWithMatch();

        $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        Sanctum::actingAs($organizer);

        // Assign first
        $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
            ['station_id' => $station->id]
        )->assertOk();

        // Unassign
        $response = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
            ['station_id' => null]
        );

        $response->assertOk();
        $response->assertJsonPath('data.station_id', null);
        $response->assertJsonPath('data.station', null);
    }

    // -------------------------------------------------------------------------
    // COMPLETED MATCH GUARD
    // -------------------------------------------------------------------------

    public function test_cannot_assign_completed_match_to_station(): void
    {
        [$organizer, $tournament, $match] = $this->makeStartedTournamentWithMatch();

        $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        // Complete the match via report-result
        $this->reportMatch($tournament, $match, $organizer, 'p1');

        $match = $match->fresh();
        $this->assertEquals('completed', $match->status);

        Sanctum::actingAs($organizer);

        $response = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
            ['station_id' => $station->id]
        );

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['status']);
        $this->assertStringContainsString(
            'Completed matches cannot be modified.',
            $response->json('errors.status.0')
        );
    }

    // -------------------------------------------------------------------------
    // MULTI-STATION / OCCUPANCY
    // -------------------------------------------------------------------------

    public function test_two_different_matches_can_be_assigned_to_two_stations(): void
    {
        [$organizer, $tournament, $match1] = $this->makeStartedTournamentWithMatch();

        $match2 = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->where('id', '!=', $match1->id)
            ->orderBy('id')
            ->firstOrFail();

        $station1 = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);
        $station2 = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        Sanctum::actingAs($organizer);

        $response1 = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match1->id}",
            ['station_id' => $station1->id]
        );
        $response1->assertOk();
        $response1->assertJsonPath('data.station_id', $station1->id);

        $response2 = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match2->id}",
            ['station_id' => $station2->id]
        );
        $response2->assertOk();
        $response2->assertJsonPath('data.station_id', $station2->id);
    }

    public function test_same_station_cannot_receive_multiple_active_match_assignments(): void
    {
        // Occupancy constraint: assigning a second pending/ongoing match to a station that
        // already has an active match returns 422 with a station_id validation error.

        [$organizer, $tournament, $match1] = $this->makeStartedTournamentWithMatch();

        $match2 = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->where('id', '!=', $match1->id)
            ->orderBy('id')
            ->firstOrFail();

        $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        Sanctum::actingAs($organizer);

        // First assignment — must succeed.
        $response1 = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match1->id}",
            ['station_id' => $station->id]
        );
        $response1->assertOk();

        // Second assignment to the same station while match1 is still pending — must be rejected.
        $response2 = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match2->id}",
            ['station_id' => $station->id]
        );
        $response2->assertUnprocessable();
        $response2->assertJsonValidationErrors(['station_id']);
        $this->assertStringContainsString(
            'Station already has an active match assigned.',
            $response2->json('errors.station_id.0')
        );

        // match2 must not have been updated.
        $this->assertNull($match2->fresh()->station_id);
    }

    // -------------------------------------------------------------------------
    // AUTH
    // -------------------------------------------------------------------------

    public function test_non_organizer_cannot_assign_match_to_station(): void
    {
        [$organizer, $tournament, $match] = $this->makeStartedTournamentWithMatch();

        $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        $otherUser = User::factory()->create();
        Sanctum::actingAs($otherUser);

        $response = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
            ['station_id' => $station->id]
        );

        $response->assertForbidden();
    }

    // -------------------------------------------------------------------------
    // VALIDATION
    // -------------------------------------------------------------------------

    public function test_nonexistent_station_returns_422(): void
    {
        [$organizer, $tournament, $match] = $this->makeStartedTournamentWithMatch();

        Sanctum::actingAs($organizer);

        $response = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
            ['station_id' => 99999]
        );

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['station_id']);
    }

    public function test_cross_tournament_station_assignment_is_rejected(): void
    {
        // station_id validation is now scoped to the route tournament via
        // Rule::exists('tournament_stations', 'id')->where('tournament_id', $tournament->id).
        // A station from Tournament B must be rejected with 422 when assigning to a match in Tournament A.

        [$organizer1, $tournament1, $matchFromT1] = $this->makeStartedTournamentWithMatch();

        $organizer2  = $this->createOrganizerWithGrant();
        $users2      = $this->createPlayers(4);
        $tournament2 = $this->createTournament($organizer2, 'single_elimination');
        $this->openRegistration($tournament2, $organizer2);
        $players2 = $this->registerPlayers($tournament2, $users2, $organizer2);
        $this->checkInPlayers($tournament2, $players2, $organizer2);
        $this->closeRegistration($tournament2, $organizer2);
        $this->startTournament($tournament2, $organizer2);

        $stationFromT2 = TournamentStation::factory()->create(['tournament_id' => $tournament2->id]);

        Sanctum::actingAs($organizer1);

        $response = $this->patchJson(
            "/api/v1/tournaments/{$tournament1->id}/matches/{$matchFromT1->id}",
            ['station_id' => $stationFromT2->id]
        );

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['station_id']);

        // match must not have been updated with the foreign station.
        $this->assertNull($matchFromT1->fresh()->station_id);
    }
}
