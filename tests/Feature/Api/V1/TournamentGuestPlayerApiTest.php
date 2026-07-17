<?php

use App\Models\ChildProfile;
use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\TournamentRound;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Auth\ActivePlayerProfileResolver;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createGuestRosterTournament(User $organizer, array $attributes = []): Tournament
{
    $tournament = Tournament::query()->create(array_merge([
        'organizer_user_id' => $organizer->id,
        'title' => 'Guest Roster Cup',
        'status' => 'registration_open',
        'max_players' => 8,
    ], $attributes));

    TournamentRegistration::query()->create([
        'tournament_id' => $tournament->id,
        'registration_type' => 'open_signup',
        'fee_type' => 'paid',
        'fee_amount' => '50.00',
        'require_payment' => true,
        'require_check_in' => false,
    ]);

    return $tournament;
}

test('the owning organizer can add a guest without creating an account or wallet transaction', function () {
    $organizer = User::factory()->create();
    app(PlayerProfileSyncService::class)->ensureAccountProfileFor($organizer);
    $tournament = createGuestRosterTournament($organizer);
    $userCount = User::query()->count();
    $profileCount = PlayerProfile::query()->count();

    Sanctum::actingAs($organizer);

    $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => '  Walk-in Blader  ',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.participant_type', TournamentPlayer::PARTICIPANT_GUEST)
        ->assertJsonPath('data.is_guest', true)
        ->assertJsonPath('data.display_name', 'Walk-in Blader')
        ->assertJsonPath('data.guest_blader_name', 'Walk-in Blader')
        ->assertJsonPath('data.user_id', null)
        ->assertJsonPath('data.user', null)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.paid_registration', false)
        ->assertJsonPath('data.is_registration_refunded', false);

    $this->assertDatabaseHas('tournament_players', [
        'tournament_id' => $tournament->id,
        'participant_type' => TournamentPlayer::PARTICIPANT_GUEST,
        'guest_blader_name' => 'Walk-in Blader',
        'guest_blader_name_normalized' => 'walk-in blader',
        'user_id' => null,
        'player_profile_id' => null,
        'added_by_user_id' => $organizer->id,
    ]);
    expect(User::query()->count())->toBe($userCount)
        ->and(PlayerProfile::query()->count())->toBe($profileCount)
        ->and(WalletTransaction::query()->count())->toBe(0);
});

test('the owning organizer can add and remove a guest from a newly created draft tournament', function () {
    $organizer = User::factory()->create();
    $tournament = createGuestRosterTournament($organizer, ['status' => 'draft']);
    Sanctum::actingAs($organizer);

    $guestId = $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => 'Draft Walk-in',
    ])->assertCreated()
        ->assertJsonPath('data.display_name', 'Draft Walk-in')
        ->json('data.id');

    $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$guestId}")
        ->assertNoContent();

    $this->assertDatabaseMissing('tournament_players', ['id' => $guestId]);
});

test('a guest remains pending when organizer check in is required', function () {
    $organizer = User::factory()->create();
    $tournament = createGuestRosterTournament($organizer);
    $tournament->registration()->update([
        'require_check_in' => true,
        'check_in_admin_only' => true,
    ]);

    Sanctum::actingAs($organizer);

    $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => 'Pending Guest',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.checked_in_at', null);
});

test('non owners and child profile contexts cannot add guest bladers', function () {
    $organizer = User::factory()->create();
    $otherUser = User::factory()->create();
    $tournament = createGuestRosterTournament($organizer);

    Sanctum::actingAs($otherUser);
    $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => 'Unauthorized Guest',
    ])->assertForbidden();

    app(PlayerProfileSyncService::class)->ensureAccountProfileFor($organizer);
    $child = ChildProfile::query()->create([
        'parent_user_id' => $organizer->id,
        'blader_name' => 'guest_manager_child',
        'first_name' => 'Guest',
        'last_name' => 'Manager',
        'gender' => 'do_not_specify',
        'birthday' => '2015-01-01',
    ]);
    $childProfile = PlayerProfile::query()->create([
        'owner_user_id' => $organizer->id,
        'user_id' => null,
        'child_profile_id' => $child->id,
        'kind' => 'child',
        'blader_name' => $child->blader_name,
        'first_name' => $child->first_name,
        'last_name' => $child->last_name,
        'gender' => $child->gender,
    ]);

    Sanctum::actingAs($organizer);
    $this->postJson(
        "/api/v1/tournaments/{$tournament->id}/guest-players",
        ['blader_name' => 'Child Added Guest'],
        [ActivePlayerProfileResolver::HEADER_NAME => (string) $childProfile->id],
    )->assertForbidden();
});

test('guest names are unique against guests and registered roster names', function () {
    $organizer = User::factory()->create();
    $registeredUser = User::factory()->create(['blader_name' => 'Alpha Blade']);
    $registeredProfile = app(PlayerProfileSyncService::class)->ensureAccountProfileFor($registeredUser);
    $tournament = createGuestRosterTournament($organizer);
    TournamentPlayer::query()->create([
        'tournament_id' => $tournament->id,
        'user_id' => $registeredUser->id,
        'player_profile_id' => $registeredProfile->id,
        'participant_type' => TournamentPlayer::PARTICIPANT_REGISTERED,
        'status' => 'active',
    ]);

    Sanctum::actingAs($organizer);

    $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => ' alpha blade ',
    ])->assertUnprocessable()->assertJsonValidationErrors('blader_name');

    $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => 'Beta Blade',
    ])->assertCreated();

    $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => '  BETA   BLADE ',
    ])->assertUnprocessable()->assertJsonValidationErrors('blader_name');

    $conflictingUser = User::factory()->create(['blader_name' => 'beta blade']);
    app(PlayerProfileSyncService::class)->ensureAccountProfileFor($conflictingUser);
    Sanctum::actingAs($conflictingUser);

    $this->postJson("/api/v1/tournaments/{$tournament->id}/players")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user_id');
});

test('guests count toward capacity and cannot be added after bracket generation', function () {
    $organizer = User::factory()->create();
    $tournament = createGuestRosterTournament($organizer, ['max_players' => 1]);
    Sanctum::actingAs($organizer);

    $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => 'Capacity Guest',
    ])->assertCreated();

    $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => 'Overflow Guest',
    ])->assertUnprocessable()->assertJsonValidationErrors('max_players');

    $tournament->update(['max_players' => 8]);
    TournamentRound::query()->create([
        'tournament_id' => $tournament->id,
        'round_number' => 1,
        'bracket_type' => 'single_elimination',
    ]);

    $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => 'Late Guest',
    ])->assertUnprocessable()->assertJsonValidationErrors('status');
});

test('the owner can remove a guest before bracket generation but not after', function () {
    $organizer = User::factory()->create();
    $tournament = createGuestRosterTournament($organizer);
    Sanctum::actingAs($organizer);

    $guestId = $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => 'Removable Guest',
    ])->assertCreated()->json('data.id');

    $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$guestId}")
        ->assertNoContent();
    $this->assertDatabaseMissing('tournament_players', ['id' => $guestId]);

    $blockedGuestId = $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => 'Bracket Guest',
    ])->assertCreated()->json('data.id');
    TournamentRound::query()->create([
        'tournament_id' => $tournament->id,
        'round_number' => 1,
        'bracket_type' => 'single_elimination',
    ]);

    $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$blockedGuestId}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
    $this->assertDatabaseHas('tournament_players', ['id' => $blockedGuestId]);
});

test('guest identity is serialized in matches and standings', function () {
    $organizer = User::factory()->create();
    $registeredUser = User::factory()->create();
    $registeredProfile = app(PlayerProfileSyncService::class)->ensureAccountProfileFor($registeredUser);
    $tournament = createGuestRosterTournament($organizer);
    Sanctum::actingAs($organizer);

    $guestId = $this->postJson("/api/v1/tournaments/{$tournament->id}/guest-players", [
        'blader_name' => 'Bracket Guest',
    ])->assertCreated()->json('data.id');
    $registered = TournamentPlayer::query()->create([
        'tournament_id' => $tournament->id,
        'user_id' => $registeredUser->id,
        'player_profile_id' => $registeredProfile->id,
        'participant_type' => TournamentPlayer::PARTICIPANT_REGISTERED,
        'status' => 'active',
    ]);
    $round = TournamentRound::query()->create([
        'tournament_id' => $tournament->id,
        'round_number' => 1,
        'bracket_type' => 'single_elimination',
    ]);
    TournamentMatch::query()->create([
        'tournament_id' => $tournament->id,
        'round_id' => $round->id,
        'participant1_id' => $guestId,
        'participant2_id' => $registered->id,
        'match_number' => 1,
        'status' => 'pending',
    ]);

    $this->getJson("/api/v1/tournaments/{$tournament->id}/matches")
        ->assertOk()
        ->assertJsonPath('data.0.participant1.display_name', 'Bracket Guest')
        ->assertJsonPath('data.0.participant1.participant_type', TournamentPlayer::PARTICIPANT_GUEST)
        ->assertJsonPath('data.0.participant1.is_guest', true);

    $standings = $this->getJson("/api/v1/tournaments/{$tournament->id}/standings")
        ->assertOk()
        ->json('data.standings');
    $guestRow = collect($standings)->firstWhere('participant_id', $guestId);

    expect($guestRow)->not->toBeNull()
        ->and(data_get($guestRow, 'participant.display_name'))->toBe('Bracket Guest')
        ->and(data_get($guestRow, 'participant.is_guest'))->toBeTrue();
});
