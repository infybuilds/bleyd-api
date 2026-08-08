<?php

namespace Tests\Feature\Api\V1;

use App\Models\Tournament;
use App\Models\TournamentRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TournamentRegistrationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_show_registration_settings_for_tournament(): void
    {
        $organizer = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Reg Settings Cup',
            'status' => 'draft',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'manual',
            'fee_type' => 'free',
            'require_check_in' => true,
        ]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/registrations");

        $response->assertOk()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.registration_type', 'manual')
            ->assertJsonPath('data.require_check_in', true);
    }

    public function test_guest_cannot_upsert_registration_settings(): void
    {
        $organizer = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'No Guest Upsert Cup',
            'status' => 'draft',
        ]);

        $response = $this->putJson("/api/v1/tournaments/{$tournament->id}/registrations", [
            'registration_type' => 'open_signup',
        ]);

        $response->assertUnauthorized();
    }

    public function test_non_organizer_cannot_upsert_registration_settings(): void
    {
        $organizer = User::factory()->create();
        $otherUser = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Only Organizer Cup',
            'status' => 'draft',
        ]);

        Sanctum::actingAs($otherUser);

        $response = $this->patchJson("/api/v1/tournaments/{$tournament->id}/registrations", [
            'registration_type' => 'open_signup',
        ]);

        $response->assertForbidden();
    }

    public function test_organizer_can_upsert_registration_settings(): void
    {
        $organizer = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Organizer Upsert Cup',
            'status' => 'draft',
        ]);

        Sanctum::actingAs($organizer);

        $createResponse = $this->putJson("/api/v1/tournaments/{$tournament->id}/registrations", [
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'fee_amount' => 50,
            'require_payment' => true,
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.registration_type', 'open_signup')
            ->assertJsonPath('data.fee_amount', '50.00')
            ->assertJsonPath('data.require_payment', true);

        $updateResponse = $this->patchJson("/api/v1/tournaments/{$tournament->id}/registrations", [
            'require_check_in' => true,
        ]);

        $updateResponse->assertOk()
            ->assertJsonPath('data.fee_amount', '50.00')
            ->assertJsonPath('data.require_check_in', true);

        $this->assertDatabaseHas('tournament_registrations', [
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'require_payment' => 1,
            'require_check_in' => 1,
        ]);
    }

    public function test_organizer_can_edit_registration_fee_during_registration(): void
    {
        // PRD-27: the fee is editable while the tournament is still in its registration period.
        $organizer = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Editable Fee Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(7),
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'fee_amount' => 50,
            'require_payment' => true,
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->patchJson("/api/v1/tournaments/{$tournament->id}/registrations", [
            'fee_type' => 'paid',
            'fee_amount' => 75,
            'require_payment' => true,
        ]);

        $response->assertOk()->assertJsonPath('data.fee_amount', '75.00');

        $this->assertDatabaseHas('tournament_registrations', [
            'tournament_id' => $tournament->id,
            'fee_type' => 'paid',
            'fee_amount' => '75.00',
        ]);
    }

    public function test_organizer_can_switch_paid_registration_to_free(): void
    {
        $organizer = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Free Registration Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(7),
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'fee_amount' => 50,
            'require_payment' => true,
        ]);

        Sanctum::actingAs($organizer);

        $this->patchJson("/api/v1/tournaments/{$tournament->id}/registrations", [
            'fee_type' => 'free',
            'fee_amount' => null,
            'require_payment' => false,
        ])->assertOk()
            ->assertJsonPath('data.fee_type', 'free')
            ->assertJsonPath('data.fee_amount', null)
            ->assertJsonPath('data.require_payment', false);

        $this->assertDatabaseHas('tournament_registrations', [
            'tournament_id' => $tournament->id,
            'fee_type' => 'free',
            'fee_amount' => null,
            'require_payment' => 0,
        ]);
    }

    public function test_organizer_cannot_edit_registration_fee_after_tournament_starts(): void
    {
        // PRD-27: once the tournament has started the fee window is closed.
        $organizer = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Started Fee Cup',
            'status' => 'ongoing',
            'starts_at' => now()->subHour(),
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'fee_amount' => 50,
            'require_payment' => true,
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->patchJson("/api/v1/tournaments/{$tournament->id}/registrations", [
            'fee_type' => 'paid',
            'fee_amount' => 75,
            'require_payment' => true,
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['fee_type', 'fee_amount', 'require_payment']);

        $this->assertDatabaseHas('tournament_registrations', [
            'tournament_id' => $tournament->id,
            'fee_amount' => '50.00',
        ]);
    }

    public function test_paid_registration_requires_a_positive_fee_amount(): void
    {
        $organizer = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Fee Validation Cup',
            'status' => 'draft',
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->putJson("/api/v1/tournaments/{$tournament->id}/registrations", [
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'require_payment' => true,
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['fee_amount']);
    }

    public function test_registration_validation_and_resource_shape_are_stable(): void
    {
        $organizer = User::factory()->create();
        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Registration Shape Cup',
            'status' => 'draft',
        ]);

        Sanctum::actingAs($organizer);

        $invalid = $this->patchJson("/api/v1/tournaments/{$tournament->id}/registrations", [
            'registration_type' => 'bad_type',
        ]);
        $invalid->assertUnprocessable()
            ->assertJsonValidationErrors(['registration_type']);

        $ok = $this->patchJson("/api/v1/tournaments/{$tournament->id}/registrations", [
            'registration_type' => 'manual',
            'fee_type' => 'free',
        ]);

        $ok->assertCreated()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'tournament_id',
                    'registration_type',
                    'fee_type',
                    'require_payment',
                    'require_check_in',
                    'created_at',
                    'updated_at',
                ],
            ]);
    }
}
