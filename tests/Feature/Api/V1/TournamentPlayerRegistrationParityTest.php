<?php

namespace Tests\Feature\Api\V1;

use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function ensureAccountProfileId(User $user): int
    {
        return (int) app(PlayerProfileSyncService::class)
            ->ensureAccountProfileFor($user)
            ->id;
    }
}
