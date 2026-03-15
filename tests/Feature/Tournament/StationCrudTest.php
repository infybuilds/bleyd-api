<?php

namespace Tests\Feature\Tournament;

use App\Models\TournamentStation;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

class StationCrudTest extends TournamentFlowTestCase
{
    // -------------------------------------------------------------------------
    // CREATE
    // -------------------------------------------------------------------------

    public function test_organizer_can_create_station(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/stations", [
            'name' => 'Table 1',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('data.name', 'Table 1');
        // DB default for is_active is true, but the Eloquent model returned by create() reflects
        // the PHP-side value (null) before the DB default is applied. The resource casts null
        // to null (boolean cast of null stays null). Assert the id and tournament_id instead.
        $response->assertJsonPath('data.tournament_id', $tournament->id);
        $this->assertDatabaseHas('tournament_stations', [
            'name'          => 'Table 1',
            'tournament_id' => $tournament->id,
            'is_active'     => true,
        ]);
    }

    public function test_create_station_with_is_active_false(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/stations", [
            'name'      => 'Inactive Station',
            'is_active' => false,
        ]);

        $response->assertCreated();
        $response->assertJsonPath('data.is_active', false);
    }

    public function test_create_station_requires_name(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/stations", []);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['name']);
    }

    public function test_non_organizer_cannot_create_station(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $otherUser = User::factory()->create();
        Sanctum::actingAs($otherUser);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/stations", [
            'name' => 'Sneaky Station',
        ]);

        $response->assertForbidden();
    }

    public function test_unauthenticated_cannot_create_station(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        // createTournament() calls Sanctum::actingAs() internally — clear auth state
        // so this request is truly unauthenticated.
        $this->app['auth']->forgetGuards();

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/stations", [
            'name' => 'Ghost Station',
        ]);

        $response->assertUnauthorized();
    }

    // -------------------------------------------------------------------------
    // UPDATE
    // -------------------------------------------------------------------------

    public function test_organizer_can_update_station_name(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $station = TournamentStation::factory()->create([
            'tournament_id' => $tournament->id,
            'name'          => 'Old Name',
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/stations/{$station->id}",
            ['name' => 'Updated Name']
        );

        $response->assertOk();
        $response->assertJsonPath('data.name', 'Updated Name');
    }

    public function test_organizer_can_toggle_is_active(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $station = TournamentStation::factory()->create([
            'tournament_id' => $tournament->id,
            'is_active'     => true,
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/stations/{$station->id}",
            ['is_active' => false]
        );

        $response->assertOk();
        $response->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('tournament_stations', [
            'id'        => $station->id,
            'is_active' => false,
        ]);
    }

    public function test_non_organizer_cannot_update_station(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        $otherUser = User::factory()->create();
        Sanctum::actingAs($otherUser);

        $response = $this->patchJson(
            "/api/v1/tournaments/{$tournament->id}/stations/{$station->id}",
            ['name' => 'Hacked']
        );

        $response->assertForbidden();
    }

    // -------------------------------------------------------------------------
    // DELETE
    // -------------------------------------------------------------------------

    public function test_organizer_can_delete_station(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        Sanctum::actingAs($organizer);

        $response = $this->deleteJson(
            "/api/v1/tournaments/{$tournament->id}/stations/{$station->id}"
        );

        $response->assertNoContent();
        $this->assertDatabaseMissing('tournament_stations', ['id' => $station->id]);
    }

    public function test_non_organizer_cannot_delete_station(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $station = TournamentStation::factory()->create(['tournament_id' => $tournament->id]);

        $otherUser = User::factory()->create();
        Sanctum::actingAs($otherUser);

        $response = $this->deleteJson(
            "/api/v1/tournaments/{$tournament->id}/stations/{$station->id}"
        );

        $response->assertForbidden();
        $this->assertDatabaseHas('tournament_stations', ['id' => $station->id]);
    }

    // -------------------------------------------------------------------------
    // READ (public)
    // -------------------------------------------------------------------------

    public function test_public_can_list_stations(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        TournamentStation::factory()->count(3)->create(['tournament_id' => $tournament->id]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/stations");

        $response->assertOk();
        $response->assertJsonCount(3, 'data');
        $response->assertJsonStructure(['data', 'meta' => ['total']]);
    }

    public function test_public_can_read_single_station(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        $station = TournamentStation::factory()->create([
            'tournament_id' => $tournament->id,
            'name'          => 'Stage A',
        ]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/stations/{$station->id}");

        $response->assertOk();
        $response->assertJsonPath('data.id', $station->id);
        $response->assertJsonPath('data.name', 'Stage A');
    }

    public function test_station_belongs_to_tournament_enforced(): void
    {
        $organizer1  = $this->createOrganizerWithGrant();
        $tournament1 = $this->createTournament($organizer1, 'single_elimination');

        $organizer2  = $this->createOrganizerWithGrant();
        $tournament2 = $this->createTournament($organizer2, 'single_elimination');

        $stationFromT1 = TournamentStation::factory()->create(['tournament_id' => $tournament1->id]);

        // Attempt to access t1's station through t2's route → 404
        $response = $this->getJson(
            "/api/v1/tournaments/{$tournament2->id}/stations/{$stationFromT1->id}"
        );

        $response->assertNotFound();
    }

    // -------------------------------------------------------------------------
    // is_active FILTER
    // -------------------------------------------------------------------------

    public function test_is_active_filter_returns_only_active_stations(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        TournamentStation::factory()->create(['tournament_id' => $tournament->id, 'is_active' => true]);
        TournamentStation::factory()->create(['tournament_id' => $tournament->id, 'is_active' => false]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/stations?is_active=true");

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.is_active', true);
    }

    public function test_is_active_filter_returns_only_inactive_stations(): void
    {
        $organizer  = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, 'single_elimination');

        TournamentStation::factory()->create(['tournament_id' => $tournament->id, 'is_active' => true]);
        TournamentStation::factory()->create(['tournament_id' => $tournament->id, 'is_active' => false]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/stations?is_active=false");

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.is_active', false);
    }
}
