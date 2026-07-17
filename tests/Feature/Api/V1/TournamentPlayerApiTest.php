<?php

namespace Tests\Feature\Api\V1;

use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\TournamentRound;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TournamentPlayerApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Resolve a user's account PlayerProfile the same way the join flow does, so seeded
     * players carry the player_profile_id the migrated (profile-actor) endpoints key on.
     */
    private function accountProfileFor(User $user): PlayerProfile
    {
        return app(PlayerProfileSyncService::class)->ensureAccountProfileFor($user);
    }

    public function test_can_list_and_show_tournament_players(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
        $profile = $this->accountProfileFor($playerUser);
        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Players Cup',
            'status' => 'draft',
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'player_profile_id' => $profile->id,
            'category_id' => $category->id,
            'status' => 'active',
        ]);

        $listResponse = $this->getJson("/api/v1/tournaments/{$tournament->id}/players?status=active");

        $listResponse->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $player->id)
            ->assertJsonPath('data.0.user.id', $profile->id);

        $showResponse = $this->getJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}");

        $showResponse->assertOk()
            ->assertJsonPath('data.id', $player->id)
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $profile->id);
    }

    public function test_authenticated_user_can_join_tournament_as_active_player_when_check_in_not_required(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user.blader_name', $joiner->blader_name)
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'user_id' => $joiner->id,
            'status' => 'active',
        ]);
    }

    public function test_authenticated_user_can_join_tournament_as_pending_player_when_check_in_required(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Pending Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => true,
            'check_in_admin_only' => true,
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user.blader_name', $joiner->blader_name)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'user_id' => $joiner->id,
            'status' => 'pending',
        ]);
    }

    public function test_authenticated_user_can_join_tournament_as_pending_player_when_check_in_is_required_even_if_self_check_in_is_enabled(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Self Check-In Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => true,
            'check_in_admin_only' => false,
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user.blader_name', $joiner->blader_name)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.checked_in_at', null);

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'user_id' => $joiner->id,
            'status' => 'pending',
            'checked_in_at' => null,
        ]);
    }

    public function test_player_can_self_check_in_when_tournament_allows_player_check_in(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
        $profile = $this->accountProfileFor($playerUser);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Self Check-In Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addMinutes(30),
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => true,
            'check_in_admin_only' => false,
            'check_in_duration' => 60,
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'player_profile_id' => $profile->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($playerUser);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}/check-in");

        $response->assertOk()
            ->assertJsonPath('data.id', $player->id)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.checked_in_by', $playerUser->id);

        $this->assertDatabaseHas('tournament_players', [
            'id' => $player->id,
            'status' => 'active',
            'checked_in_by' => $playerUser->id,
        ]);
    }

    public function test_player_self_check_in_is_rejected_when_admin_only_check_in_is_enabled(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
        $profile = $this->accountProfileFor($playerUser);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Admin Check-In Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addMinutes(30),
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => true,
            'check_in_admin_only' => true,
            'check_in_duration' => 60,
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'player_profile_id' => $profile->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($playerUser);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}/check-in");

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['check_in_admin_only']);
    }

    public function test_user_cannot_join_same_tournament_twice(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();
        $profile = $this->accountProfileFor($joiner);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Unique Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $joiner->id,
            'player_profile_id' => $profile->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['user_id']);
    }

    public function test_user_cannot_join_tournament_when_it_is_ongoing(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Ongoing Locked Cup',
            'status' => 'ongoing',
            'starts_at' => now()->addHour(),
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_registration_open_tournament_is_joinable_regardless_of_start_time(): void
    {
        // Post-migration the registration gate is status-driven only: an organizer closes
        // registration by moving the status (registration_closed / ongoing), not via
        // starts_at. A registration_open tournament therefore remains joinable even if its
        // scheduled start has passed (the closed/ongoing cases are covered by other tests).
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Started Open Cup',
            'status' => 'registration_open',
            'starts_at' => now()->subMinute(),
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.user.blader_name', $joiner->blader_name);
    }

    public function test_user_cannot_join_tournament_when_it_is_completed(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Completed Locked Cup',
            'status' => 'completed',
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_non_organizer_cannot_add_other_user_to_tournament_players(): void
    {
        $organizer = User::factory()->create();
        $actor = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherProfile = $this->accountProfileFor($otherUser);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Restricted Add Cup',
            'status' => 'registration_open',
        ]);

        Sanctum::actingAs($actor);

        // A non-organizer may only register their own active profile; targeting another
        // blader's profile is forbidden.
        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [
            'user_id' => $otherProfile->id,
        ]);

        $response->assertForbidden();
    }

    public function test_organizer_can_check_in_update_and_remove_player(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
        $profile = $this->accountProfileFor($playerUser);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Manage Players Cup',
            'status' => 'registration_open',
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'player_profile_id' => $profile->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $updateResponse = $this->patchJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}", [
            'check_in' => true,
            'status' => 'active',
            'seed' => 3,
        ]);

        $updateResponse->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.seed', 3)
            ->assertJsonPath('data.checked_in_by', $organizer->id);

        $this->assertDatabaseHas('tournament_players', [
            'id' => $player->id,
            'status' => 'active',
            'seed' => 3,
            'checked_in_by' => $organizer->id,
        ]);

        $deleteResponse = $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}");
        $deleteResponse->assertNoContent();

        $this->assertDatabaseMissing('tournament_players', [
            'id' => $player->id,
        ]);
    }

    public function test_organizer_cannot_remove_registered_player_after_bracket_generation_or_tournament_start(): void
    {
        $organizer = User::factory()->create();
        Sanctum::actingAs($organizer);

        foreach (['ongoing', 'completed'] as $status) {
            $playerUser = User::factory()->create();
            $profile = $this->accountProfileFor($playerUser);
            $tournament = Tournament::query()->create([
                'organizer_user_id' => $organizer->id,
                'title' => "{$status} Removal Guard Cup",
                'status' => $status,
            ]);
            $player = TournamentPlayer::query()->create([
                'tournament_id' => $tournament->id,
                'user_id' => $playerUser->id,
                'player_profile_id' => $profile->id,
                'status' => 'active',
            ]);

            $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}")
                ->assertUnprocessable()
                ->assertJsonValidationErrors('status');

            $this->assertDatabaseHas('tournament_players', ['id' => $player->id]);
        }

        $playerUser = User::factory()->create();
        $profile = $this->accountProfileFor($playerUser);
        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Generated Bracket Removal Guard Cup',
            'status' => 'registration_closed',
        ]);
        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'player_profile_id' => $profile->id,
            'status' => 'active',
        ]);
        TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket_type' => 'single_elimination',
        ]);

        $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('tournament_players', ['id' => $player->id]);
    }

    public function test_player_resource_shape_is_stable(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
        $profile = $this->accountProfileFor($playerUser);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Player Shape Cup',
            'status' => 'draft',
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'player_profile_id' => $profile->id,
            'status' => 'pending',
        ]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}");
        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'tournament_id',
                    'user_id',
                    'status',
                    'wins',
                    'losses',
                    'draws',
                    'user',
                    'created_at',
                    'updated_at',
                ],
            ]);
    }

    public function test_player_can_request_withdrawal_before_tournament_start_when_not_checked_in(): void
    {
        // PRD-28: self-exit is now a request (no instant removal); the player stays until approval.
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
        $profile = $this->accountProfileFor($playerUser);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Self Withdraw Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'player_profile_id' => $profile->id,
            'status' => 'pending',
            'checked_in_at' => null,
        ]);

        Sanctum::actingAs($playerUser);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}/withdrawal-request")
            ->assertOk()
            ->assertJsonPath('data.withdrawal_status', 'requested');

        $this->assertDatabaseHas('tournament_players', [
            'id' => $player->id,
            'withdrawal_status' => 'requested',
        ]);
    }

    public function test_player_cannot_request_withdrawal_if_checked_in(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
        $profile = $this->accountProfileFor($playerUser);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Checked In Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'player_profile_id' => $profile->id,
            'status' => 'active',
            'checked_in_at' => now(),
            'checked_in_by' => $organizer->id,
        ]);

        Sanctum::actingAs($playerUser);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}/withdrawal-request")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['checked_in_at']);
    }

    public function test_player_cannot_request_withdrawal_after_tournament_has_started_or_completed(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
        $profile = $this->accountProfileFor($playerUser);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Started Cup',
            'status' => 'registration_open',
            'starts_at' => now()->subMinute(),
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'player_profile_id' => $profile->id,
            'status' => 'active',
        ]);

        Sanctum::actingAs($playerUser);

        foreach (['ongoing', 'completed'] as $status) {
            $tournament->update(['status' => $status]);

            $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}/withdrawal-request")
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['status']);

            $this->assertDatabaseHas('tournament_players', [
                'id' => $player->id,
                'withdrawal_status' => TournamentPlayer::WITHDRAWAL_NONE,
            ]);
        }
    }

    public function test_non_organizer_non_owner_cannot_remove_player_entry(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
        $profile = $this->accountProfileFor($playerUser);
        $outsider = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Ownership Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'player_profile_id' => $profile->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($outsider);

        $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}")
            ->assertForbidden();
    }

    public function test_admin_and_moderator_cannot_join_tournament_as_players(): void
    {
        $organizer = User::factory()->create();
        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Restricted Join Cup',
            'status' => 'registration_open',
        ]);

        Role::findOrCreate('admin', 'sanctum');
        Role::findOrCreate('moderator', 'sanctum');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [])
            ->assertForbidden();

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');
        Sanctum::actingAs($moderator);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [])
            ->assertForbidden();
    }
}
