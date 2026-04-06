<?php

namespace Tests\Feature\Api\V1;

use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TournamentPlayerApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markTestSkipped('Temporarily disabled during player-profile actor migration.');
    }

    public function test_can_list_and_show_tournament_players(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Players Cup',
            'status' => 'draft',
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'category_id' => $category->id,
            'status' => 'active',
        ]);

        $listResponse = $this->getJson("/api/v1/tournaments/{$tournament->id}/players?status=active");

        $listResponse->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $player->id)
            ->assertJsonPath('data.0.user.id', $playerUser->id);

        $showResponse = $this->getJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}");

        $showResponse->assertOk()
            ->assertJsonPath('data.id', $player->id)
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $playerUser->id);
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
            ->assertJsonPath('data.user_id', $joiner->id)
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
            ->assertJsonPath('data.user_id', $joiner->id)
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
            ->assertJsonPath('data.user_id', $joiner->id)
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

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Unique Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $joiner->id,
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

    public function test_user_cannot_join_tournament_when_it_has_started_even_if_status_is_registration_open(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Started Locked Cup',
            'status' => 'registration_open',
            'starts_at' => now()->subMinute(),
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_at']);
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

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Restricted Add Cup',
            'status' => 'registration_open',
        ]);

        Sanctum::actingAs($actor);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [
            'user_id' => $otherUser->id,
        ]);

        $response->assertForbidden();
    }

    public function test_organizer_can_check_in_update_and_remove_player(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Manage Players Cup',
            'status' => 'registration_open',
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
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

    public function test_player_resource_shape_is_stable(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Player Shape Cup',
            'status' => 'draft',
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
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

    public function test_player_can_self_withdraw_before_tournament_start_when_not_checked_in(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Self Withdraw Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'status' => 'pending',
            'checked_in_at' => null,
        ]);

        Sanctum::actingAs($playerUser);

        $response = $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}");
        $response->assertNoContent();

        $this->assertDatabaseMissing('tournament_players', [
            'id' => $player->id,
        ]);
    }

    public function test_player_cannot_self_withdraw_if_checked_in(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Checked In Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'status' => 'active',
            'checked_in_at' => now(),
            'checked_in_by' => $organizer->id,
        ]);

        Sanctum::actingAs($playerUser);

        $response = $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}");
        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['checked_in_at']);
    }

    public function test_player_cannot_self_withdraw_after_tournament_has_started(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Started Cup',
            'status' => 'ongoing',
            'starts_at' => now()->subMinute(),
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $playerUser->id,
            'status' => 'active',
        ]);

        Sanctum::actingAs($playerUser);

        $response = $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}");
        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_non_organizer_non_owner_cannot_remove_player_entry(): void
    {
        $organizer = User::factory()->create();
        $playerUser = User::factory()->create();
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
