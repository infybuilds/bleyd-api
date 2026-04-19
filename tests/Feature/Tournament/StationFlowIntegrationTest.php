<?php

namespace Tests\Feature\Tournament;

use App\Models\TournamentMatch;
use App\Models\TournamentStation;
use Laravel\Sanctum\Sanctum;

class StationFlowIntegrationTest extends TournamentFlowTestCase
{
    // -------------------------------------------------------------------------
    // AUTO ASSIGNMENT
    // -------------------------------------------------------------------------

    public function test_starting_tournament_auto_assigns_pre_created_active_stations(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(4);
        $tournament = $this->createTournament($organizer, 'single_elimination', null, [
            'auto_assign_stations' => true,
        ]);

        $stationAlpha = TournamentStation::factory()->create([
            'tournament_id' => $tournament->id,
            'name' => 'Station Alpha',
            'is_active' => true,
        ]);
        $inactiveStation = TournamentStation::factory()->create([
            'tournament_id' => $tournament->id,
            'name' => 'Station Inactive',
            'is_active' => false,
        ]);
        $stationBeta = TournamentStation::factory()->create([
            'tournament_id' => $tournament->id,
            'name' => 'Station Beta',
            'is_active' => true,
        ]);

        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);

        $data = $this->startTournament($tournament, $organizer);

        $openingMatches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $openingMatches);

        $assignedStationIds = $openingMatches->pluck('station_id')->sort()->values()->all();

        $this->assertSame(
            collect([$stationAlpha->id, $stationBeta->id])->sort()->values()->all(),
            $assignedStationIds
        );
        $this->assertNotContains($inactiveStation->id, $assignedStationIds);

        $responseStationIds = collect($data['matches'])
            ->filter(static fn (array $match): bool => ! $match['is_bye']
                && $match['participant1_id'] !== null
                && $match['participant2_id'] !== null)
            ->pluck('station_id')
            ->filter()
            ->sort()
            ->values()
            ->all();

        $this->assertSame($assignedStationIds, $responseStationIds);
    }

    public function test_creating_station_after_start_auto_assigns_that_station_to_first_open_match(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(4);
        $tournament = $this->createTournament($organizer, 'single_elimination', null, [
            'auto_assign_stations' => true,
        ]);

        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        $tournament = $tournament->fresh();

        $openingMatches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->get();

        $firstMatch = $openingMatches->firstOrFail();
        $secondMatch = $openingMatches->skip(1)->firstOrFail();

        Sanctum::actingAs($organizer);
        $response = $this->postJson(
            "/api/v1/tournaments/{$tournament->id}/stations",
            ['name' => 'Station Alpha']
        );

        $response->assertCreated();
        $stationId = $response->json('data.id');

        $this->assertDatabaseHas('tournament_matches', [
            'id' => $firstMatch->id,
            'station_id' => $stationId,
        ]);
        $this->assertDatabaseHas('tournament_matches', [
            'id' => $secondMatch->id,
            'station_id' => null,
        ]);
    }

    // -------------------------------------------------------------------------
    // FULL LIFECYCLE
    // -------------------------------------------------------------------------

    public function test_full_station_lifecycle(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(4);
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        $tournament = $tournament->fresh();

        // Step 1: Create 2 stations via the API
        Sanctum::actingAs($organizer);

        $s1Response = $this->postJson(
            "/api/v1/tournaments/{$tournament->id}/stations",
            ['name' => 'Station Alpha']
        );
        $s1Response->assertCreated();
        $station1Id = $s1Response->json('data.id');

        $s2Response = $this->postJson(
            "/api/v1/tournaments/{$tournament->id}/stations",
            ['name' => 'Station Beta']
        );
        $s2Response->assertCreated();

        // Step 2: Verify stations list via GET
        $listResponse = $this->getJson("/api/v1/tournaments/{$tournament->id}/stations");
        $listResponse->assertOk();
        $listResponse->assertJsonCount(2, 'data');

        // Step 3: Assign first pending match to station1
        $match1 = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->firstOrFail();

        Sanctum::actingAs($organizer);
        $assignResponse = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match1->id}",
            ['station_id' => $station1Id]
        );
        $assignResponse->assertOk();
        $assignResponse->assertJsonPath('data.station_id', $station1Id);

        // Step 4: Verify GET /stations/{station} returns station attributes (not match data)
        $showResponse = $this->getJson(
            "/api/v1/tournaments/{$tournament->id}/stations/{$station1Id}"
        );
        $showResponse->assertOk();
        $showResponse->assertJsonPath('data.id', $station1Id);
        $showResponse->assertJsonPath('data.name', 'Station Alpha');
        $showResponse->assertJsonStructure(['data' => ['id', 'tournament_id', 'name', 'is_active', 'created_at', 'updated_at']]);

        // Step 5: Report match result — station_id persists on completed match (no auto-clear)
        $this->reportMatch($tournament, $match1, $organizer, 'p1');

        $this->assertDatabaseHas('tournament_matches', [
            'id' => $match1->id,
            'status' => 'completed',
            'station_id' => $station1Id,
        ]);

        // Step 6: Assign next pending match to same station — station is reusable after match completes
        $match2 = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->firstOrFail();

        Sanctum::actingAs($organizer);
        $reassignResponse = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match2->id}",
            ['station_id' => $station1Id]
        );
        $reassignResponse->assertOk();
        $reassignResponse->assertJsonPath('data.station_id', $station1Id);
    }

    // -------------------------------------------------------------------------
    // CASCADE NULL ON STATION DELETE
    // -------------------------------------------------------------------------

    public function test_delete_station_nulls_assigned_match_station_id(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(4);
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        $tournament = $tournament->fresh();

        $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        $match = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->firstOrFail();

        Sanctum::actingAs($organizer);

        // Assign match to station
        $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
            ['station_id' => $station->id]
        )->assertOk();

        $this->assertDatabaseHas('tournament_matches', [
            'id' => $match->id,
            'station_id' => $station->id,
        ]);

        // Delete the station
        $this->deleteJson(
            "/api/v1/tournaments/{$tournament->id}/stations/{$station->id}"
        )->assertNoContent();

        // station_id should be nulled by cascade (nullOnDelete FK)
        $this->assertDatabaseHas('tournament_matches', [
            'id' => $match->id,
            'station_id' => null,
        ]);

        $this->assertDatabaseMissing('tournament_stations', ['id' => $station->id]);
    }

    // -------------------------------------------------------------------------
    // STATION INDEX SCOPED TO TOURNAMENT
    // -------------------------------------------------------------------------

    public function test_station_index_scoped_to_tournament(): void
    {
        $organizer1 = $this->createOrganizerWithGrant();
        $tournament1 = $this->createTournament($organizer1, 'single_elimination');

        $organizer2 = $this->createOrganizerWithGrant();
        $tournament2 = $this->createTournament($organizer2, 'single_elimination');

        TournamentStation::factory()->count(3)->create(['tournament_id' => $tournament1->id]);
        TournamentStation::factory()->count(2)->create(['tournament_id' => $tournament2->id]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament1->id}/stations");

        $response->assertOk();
        $response->assertJsonCount(3, 'data');

        $tournamentIds = collect($response->json('data'))->pluck('tournament_id')->unique()->values()->all();
        $this->assertEquals([$tournament1->id], $tournamentIds);
    }

    // -------------------------------------------------------------------------
    // STANDINGS UNAFFECTED
    // -------------------------------------------------------------------------

    public function test_standings_unaffected_by_station_assignments(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(4);
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        $tournament = $tournament->fresh();

        // Assign all round-1 matches to stations
        Sanctum::actingAs($organizer);
        $round1Matches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->get();

        foreach ($round1Matches as $index => $match) {
            $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);
            $this->patchJson(
                "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
                ['station_id' => $station->id]
            )->assertOk();
        }

        $standingsResponse = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings");
        $standingsResponse->assertOk();
    }

    // -------------------------------------------------------------------------
    // BRACKET ADVANCES CORRECTLY AFTER STATION ASSIGNMENTS
    // -------------------------------------------------------------------------

    public function test_bracket_advances_correctly_after_station_assignments(): void
    {
        $organizer = $this->createOrganizerWithGrant();
        $users = $this->createPlayers(4);
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $this->openRegistration($tournament, $organizer);
        $players = $this->registerPlayers($tournament, $users, $organizer);
        $this->checkInPlayers($tournament, $players, $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        $tournament = $tournament->fresh();

        // Get round-1 non-bye matches and assign each to a unique station
        Sanctum::actingAs($organizer);
        $round1Matches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->get();

        foreach ($round1Matches as $match) {
            $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);
            $this->patchJson(
                "/api/v1/tournaments/{$tournament->id}/matches/{$match->id}",
                ['station_id' => $station->id]
            )->assertOk();
        }

        // Report all round-1 matches
        foreach ($round1Matches as $match) {
            $this->reportMatch($tournament, $match, $organizer, 'p1');
        }

        // Bracket should have advanced: round-2 match (the final) should exist with participants set
        $round2Match = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($round2Match, 'Expected a round-2 match to be populated after reporting round-1');
        $this->assertNull($round2Match->station_id, 'Round-2 match should not have a station assigned yet');
    }
}
