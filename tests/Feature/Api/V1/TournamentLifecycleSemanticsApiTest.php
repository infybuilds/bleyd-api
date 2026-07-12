<?php

use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('registration remains open after the scheduled start until the tournament is manually started', function () {
    $organizer = User::factory()->create();
    $joiner = User::factory()->create();
    $joinerProfileId = lifecycleAccountProfileId($joiner);

    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'title' => 'Late Start Registration Cup',
        'status' => 'registration_open',
        'starts_at' => now()->subHour(),
    ]);

    TournamentRegistration::query()->create([
        'tournament_id' => $tournament->id,
        'registration_type' => 'open_signup',
        'require_check_in' => false,
    ]);

    Sanctum::actingAs($joiner);

    $this->withHeader('X-Active-Player-Profile', (string) $joinerProfileId)
        ->postJson("/api/v1/tournaments/{$tournament->id}/players", [])
        ->assertCreated()
        ->assertJsonPath('data.user_id', $joinerProfileId)
        ->assertJsonPath('data.status', 'active');

    $this->assertDatabaseHas('tournament_players', [
        'tournament_id' => $tournament->id,
        'player_profile_id' => $joinerProfileId,
        'status' => 'active',
    ]);
});

test('registration stays pending after the scheduled start when check in is required', function () {
    $organizer = User::factory()->create();
    $joiner = User::factory()->create();
    $joinerProfileId = lifecycleAccountProfileId($joiner);

    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'title' => 'Late Start Pending Registration Cup',
        'status' => 'registration_open',
        'starts_at' => now()->subHour(),
    ]);

    TournamentRegistration::query()->create([
        'tournament_id' => $tournament->id,
        'registration_type' => 'open_signup',
        'require_check_in' => true,
        'check_in_admin_only' => false,
    ]);

    Sanctum::actingAs($joiner);

    $this->withHeader('X-Active-Player-Profile', (string) $joinerProfileId)
        ->postJson("/api/v1/tournaments/{$tournament->id}/players", [])
        ->assertCreated()
        ->assertJsonPath('data.user_id', $joinerProfileId)
        ->assertJsonPath('data.status', 'pending');

    $this->assertDatabaseHas('tournament_players', [
        'tournament_id' => $tournament->id,
        'player_profile_id' => $joinerProfileId,
        'status' => 'pending',
    ]);
});

test('players can still request withdrawal after the scheduled start while the tournament is not ongoing', function () {
    // PRD-28: the withdrawal WINDOW stays open while registration is open (status not ongoing),
    // even after the scheduled start passes — the request is accepted (removal awaits approval).
    $organizer = User::factory()->create();
    $playerUser = User::factory()->create();
    $playerProfileId = lifecycleAccountProfileId($playerUser);

    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'title' => 'Late Start Withdraw Cup',
        'status' => 'registration_open',
        'starts_at' => now()->subHour(),
    ]);

    $player = TournamentPlayer::query()->create([
        'tournament_id' => $tournament->id,
        'user_id' => $playerUser->id,
        'player_profile_id' => $playerProfileId,
        'status' => 'active',
        'checked_in_at' => null,
    ]);

    Sanctum::actingAs($playerUser);

    $this->withHeader('X-Active-Player-Profile', (string) $playerProfileId)
        ->postJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}/withdrawal-request")
        ->assertOk()
        ->assertJsonPath('data.withdrawal_status', 'requested');

    $this->assertDatabaseHas('tournament_players', [
        'id' => $player->id,
        'withdrawal_status' => 'requested',
    ]);
});

test('player self check in stays open after the scheduled start until the tournament is manually started', function () {
    $organizer = User::factory()->create();
    $playerUser = User::factory()->create();
    $playerProfileId = lifecycleAccountProfileId($playerUser);

    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'title' => 'Late Start Check-In Cup',
        'status' => 'registration_open',
        'starts_at' => now()->subHour(),
    ]);

    TournamentRegistration::query()->create([
        'tournament_id' => $tournament->id,
        'registration_type' => 'open_signup',
        'require_check_in' => true,
        'check_in_admin_only' => false,
        'check_in_duration' => 90,
    ]);

    $player = TournamentPlayer::query()->create([
        'tournament_id' => $tournament->id,
        'user_id' => $playerUser->id,
        'player_profile_id' => $playerProfileId,
        'status' => 'pending',
    ]);

    Sanctum::actingAs($playerUser);

    $this->withHeader('X-Active-Player-Profile', (string) $playerProfileId)
        ->postJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.id', $player->id)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.checked_in_by', $playerUser->id);
});

function lifecycleAccountProfileId(User $user): int
{
    return (int) app(PlayerProfileSyncService::class)
        ->ensureAccountProfileFor($user)
        ->id;
}
