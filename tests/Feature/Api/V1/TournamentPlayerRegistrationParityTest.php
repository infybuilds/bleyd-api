<?php

namespace Tests\Feature\Api\V1;

use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TournamentPlayerRegistrationParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_self_join_is_blocked_for_manual_registration_tournaments(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();
        $joinerProfileId = $this->ensureAccountProfileId($joiner);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Manual Registration Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'manual',
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['registration_type']);

        $this->assertDatabaseMissing('tournament_players', [
            'tournament_id' => $tournament->id,
            'player_profile_id' => $joinerProfileId,
        ]);
    }

    public function test_organizer_can_add_players_in_manual_registration_tournaments(): void
    {
        $organizer = User::factory()->create();
        $targetUser = User::factory()->create();
        $targetProfileId = $this->ensureAccountProfileId($targetUser);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Organizer Manual Add Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'manual',
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [
            'user_id' => $targetProfileId,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $targetProfileId)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'user_id' => $targetUser->id,
            'player_profile_id' => $targetProfileId,
            'status' => 'pending',
        ]);
    }

    public function test_join_is_blocked_when_tournament_reaches_max_players(): void
    {
        $organizer = User::factory()->create();
        $existingUser = User::factory()->create();
        $existingProfileId = $this->ensureAccountProfileId($existingUser);
        $joiner = User::factory()->create();
        $joinerProfileId = $this->ensureAccountProfileId($joiner);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Capacity Cup',
            'status' => 'registration_open',
            'max_players' => 1,
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => false,
        ]);

        TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $existingUser->id,
            'player_profile_id' => $existingProfileId,
            'status' => 'active',
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['max_players']);

        $this->assertDatabaseMissing('tournament_players', [
            'tournament_id' => $tournament->id,
            'player_profile_id' => $joinerProfileId,
        ]);
    }

    public function test_paid_self_join_requires_payment_proof_upload(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();
        $joinerProfileId = $this->ensureAccountProfileId($joiner);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Paid Registration Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'require_payment' => true,
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $joinerProfileId)
            ->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_proof_file']);

        $this->assertDatabaseMissing('tournament_players', [
            'tournament_id' => $tournament->id,
            'player_profile_id' => $joinerProfileId,
        ]);
    }

    public function test_paid_self_join_stores_payment_proof_upload(): void
    {
        Storage::fake('public');

        $organizer = User::factory()->create();
        $joiner = User::factory()->create();
        $joinerProfileId = $this->ensureAccountProfileId($joiner);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Paid Proof Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'require_payment' => true,
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $joinerProfileId)
            ->post("/api/v1/tournaments/{$tournament->id}/players", [
                'payment_proof_file' => UploadedFile::fake()->image('payment-proof.jpg'),
            ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.user_id', $joinerProfileId)
            ->assertJsonPath('data.status', 'active');

        $paymentProofPath = $response->json('data.payment_proof_path');
        $this->assertIsString($paymentProofPath);
        Storage::disk('public')->assertExists($paymentProofPath);
        $response->assertJsonPath('data.payment_proof_url', Storage::disk('public')->url($paymentProofPath));

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'player_profile_id' => $joinerProfileId,
            'status' => 'active',
            'payment_proof_path' => $paymentProofPath,
        ]);
    }

    private function ensureAccountProfileId(User $user): int
    {
        return (int) app(PlayerProfileSyncService::class)
            ->ensureAccountProfileFor($user)
            ->id;
    }
}
