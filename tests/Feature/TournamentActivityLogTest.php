<?php

use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentActivityLog;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentStation;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('records tournament actions with readable descriptions and actor snapshots', function () {
    $organizer = User::factory()->create([
        'blader_name' => 'Log Master',
        'email_verified_at' => now(),
    ]);
    Sanctum::actingAs($organizer);

    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'title' => 'Activity Cup',
        'status' => 'registration_open',
        'visibility' => 'public',
    ]);
    $profile = PlayerProfile::query()->create([
        'owner_user_id' => $organizer->id,
        'kind' => 'account',
        'blader_name' => 'Test Blader',
        'first_name' => 'Test',
        'last_name' => 'Blader',
        'gender' => 'prefer_not_to_say',
    ]);
    $player = TournamentPlayer::query()->create([
        'tournament_id' => $tournament->id,
        'player_profile_id' => $profile->id,
        'participant_type' => TournamentPlayer::PARTICIPANT_REGISTERED,
        'status' => 'pending',
    ]);
    $player->update(['status' => 'active', 'checked_in_at' => now(), 'checked_in_by' => $organizer->id]);

    Wallet::query()->create(['user_id' => $organizer->id, 'balance_bz_minor' => 10000]);
    app(WalletService::class)->transferTournamentRegistrationFee(
        payer: $organizer,
        recipient: $organizer,
        amountMinor: 2500,
        sourceType: TournamentPlayer::class,
        sourceId: $player->id,
    );
    app(WalletService::class)->refundTournamentRegistrationFee(
        originalPayer: $organizer,
        originalRecipient: $organizer,
        amountMinor: 2500,
        sourceType: TournamentPlayer::class,
        sourceId: $player->id,
    );

    $station = TournamentStation::query()->create([
        'tournament_id' => $tournament->id,
        'name' => 'Stadium A',
        'is_active' => true,
    ]);
    $match = TournamentMatch::query()->create([
        'tournament_id' => $tournament->id,
        'participant1_id' => $player->id,
        'participant2_id' => null,
        'match_number' => 1,
        'status' => 'pending',
    ]);
    $match->update(['station_id' => $station->id]);
    $match->update([
        'status' => 'completed',
        'result' => 'p1',
        'winner_player_id' => $player->id,
        'participant1_score' => 3,
        'participant2_score' => 0,
    ]);

    expect(TournamentActivityLog::query()->where('tournament_id', $tournament->id)->pluck('action'))
        ->toContain(
            'tournament.created',
            'registration.joined',
            'registration.checked_in',
            'registration.status.active',
            'fee.paid',
            'fee.refunded',
            'station.created',
            'match.station_updated',
            'match.result_reported',
        );

    $joinLog = TournamentActivityLog::query()->where('action', 'registration.joined')->firstOrFail();
    expect($joinLog->actor_name)->toBe('Log Master')
        ->and($joinLog->description)->toBe('Test Blader requested to join the tournament.');
});

it('returns newest activity first and filters by category', function () {
    $organizer = User::factory()->create(['email_verified_at' => now()]);
    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'title' => 'Public Log Cup',
        'status' => 'registration_open',
        'visibility' => 'public',
    ]);

    TournamentActivityLog::query()->create([
        'tournament_id' => $tournament->id,
        'actor_name' => 'Tournament Organizer',
        'category' => 'registration',
        'action' => 'registration.joined',
        'description' => 'Alpha joined the tournament.',
        'created_at' => now()->subMinute(),
    ]);
    $newest = TournamentActivityLog::query()->create([
        'tournament_id' => $tournament->id,
        'actor_name' => 'Tournament Organizer',
        'category' => 'match',
        'action' => 'match.result_reported',
        'description' => 'Alpha won Match #1: Alpha vs Beta, 3-1.',
        'created_at' => now(),
    ]);

    $this->getJson("/api/v1/tournaments/{$tournament->id}/activity-logs?category=match")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $newest->id)
        ->assertJsonPath('data.0.actor.name', 'Tournament Organizer')
        ->assertJsonPath('data.0.category', 'match')
        ->assertJsonStructure(['data', 'links', 'meta']);
});

it('applies private tournament visibility rules to activity logs', function () {
    $organizer = User::factory()->create(['email_verified_at' => now()]);
    $privateTournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'title' => 'Private Log Cup',
        'status' => 'registration_open',
        'visibility' => 'private',
    ]);

    $this->getJson("/api/v1/tournaments/{$privateTournament->id}/activity-logs")
        ->assertNotFound();

    Sanctum::actingAs($organizer);

    $this->getJson("/api/v1/tournaments/{$privateTournament->id}/activity-logs")
        ->assertOk()
        ->assertJsonPath('data.0.action', 'tournament.created');
});
