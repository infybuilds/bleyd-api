<?php

use App\Models\Tournament;
use App\Models\TournamentDoubleStageSetting;
use App\Models\TournamentFormat;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use App\Models\TournamentSwissSetting;
use App\Models\TournamentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('tournament detail resolves swiss round settings when totals were never configured', function () {
    $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
    $tournament = Tournament::query()->create([
        'organizer_user_id' => User::factory()->create()->id,
        'format_id' => $swiss->id,
        'title' => 'Swiss Detail Cup',
        'status' => 'registration_open',
        'max_players' => 8,
    ]);

    $response = $this->getJson("/api/v1/tournaments/{$tournament->id}");

    $response->assertOk()
        ->assertJsonPath('data.swiss_settings.total_rounds', 3)
        ->assertJsonPath('data.swiss_settings.initial_total_rounds', 3)
        ->assertJsonPath('data.swiss_settings.minimum_total_rounds', 3)
        ->assertJsonPath('data.swiss_settings.maximum_total_rounds', 8);
});

test('organizer can increase swiss rounds up to the preserved initial plus five limit', function () {
    $organizer = User::factory()->create();
    $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'format_id' => $swiss->id,
        'title' => 'Swiss Edit Cup',
        'status' => 'ongoing',
    ]);

    TournamentSwissSetting::query()->create([
        'tournament_id' => $tournament->id,
        'points_match_win' => 1.0,
        'points_match_tie' => 0.5,
        'points_game_win' => 0.0,
        'points_game_tie' => 0.0,
        'points_bye' => 1.0,
        'total_rounds' => 3,
        'initial_total_rounds' => 3,
    ]);

    Sanctum::actingAs($organizer);

    $this->patchJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/settings", [
        'total_rounds' => 8,
    ])->assertOk()
        ->assertJsonPath('data.swiss_settings.total_rounds', 8)
        ->assertJsonPath('data.swiss_settings.initial_total_rounds', 3)
        ->assertJsonPath('data.swiss_settings.maximum_total_rounds', 8);

    $this->assertDatabaseHas('tournament_swiss_settings', [
        'tournament_id' => $tournament->id,
        'total_rounds' => 8,
        'initial_total_rounds' => 3,
    ]);
});

test('swiss round editing blocks values above the preserved initial plus five limit', function () {
    $organizer = User::factory()->create();
    $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'format_id' => $swiss->id,
        'title' => 'Swiss Limit Cup',
        'status' => 'ongoing',
    ]);

    TournamentSwissSetting::query()->create([
        'tournament_id' => $tournament->id,
        'points_match_win' => 1.0,
        'points_match_tie' => 0.5,
        'points_game_win' => 0.0,
        'points_game_tie' => 0.0,
        'points_bye' => 1.0,
        'total_rounds' => 3,
        'initial_total_rounds' => 3,
    ]);

    Sanctum::actingAs($organizer);

    $this->patchJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/settings", [
        'total_rounds' => 9,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['total_rounds']);
});

test('swiss next round generation is blocked once the configured total has been reached', function () {
    $organizer = User::factory()->create();
    $players = User::factory()->count(4)->create();
    $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'format_id' => $swiss->id,
        'title' => 'Swiss Cap Cup',
        'status' => 'ongoing',
    ]);

    TournamentSwissSetting::query()->create([
        'tournament_id' => $tournament->id,
        'points_match_win' => 1.0,
        'points_match_tie' => 0.5,
        'points_game_win' => 0.0,
        'points_game_tie' => 0.0,
        'points_bye' => 1.0,
        'total_rounds' => 2,
        'initial_total_rounds' => 2,
    ]);

    $tournamentPlayers = collect($players)->values()->map(
        fn (User $user, int $index): TournamentPlayer => TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $user->id,
            'status' => 'active',
            'seed' => $index + 1,
        ])
    );

    $round1 = TournamentRound::query()->create([
        'tournament_id' => $tournament->id,
        'round_number' => 1,
        'bracket' => 'upper',
        'bracket_type' => 'swiss',
    ]);
    $round2 = TournamentRound::query()->create([
        'tournament_id' => $tournament->id,
        'round_number' => 2,
        'bracket' => 'upper',
        'bracket_type' => 'swiss',
    ]);

    createCompletedSwissMatch($tournament, $round1, (int) $tournamentPlayers[0]->id, (int) $tournamentPlayers[1]->id);
    createCompletedSwissMatch($tournament, $round1, (int) $tournamentPlayers[2]->id, (int) $tournamentPlayers[3]->id);
    createCompletedSwissMatch($tournament, $round2, (int) $tournamentPlayers[0]->id, (int) $tournamentPlayers[2]->id);
    createCompletedSwissMatch($tournament, $round2, (int) $tournamentPlayers[1]->id, (int) $tournamentPlayers[3]->id);

    Sanctum::actingAs($organizer);

    $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/generate-next-round")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['total_rounds']);
});

test('double-stage swiss detail resolves a group-aware round range', function () {
    $organizer = User::factory()->create();
    $single = TournamentFormat::query()->create(['name' => 'single_elimination']);
    $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
    $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);

    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'type_id' => $doubleStage->id,
        'format_id' => $single->id,
        'title' => 'Double Stage Swiss Detail Cup',
        'status' => 'registration_open',
        'max_players' => 7,
    ]);

    TournamentDoubleStageSetting::query()->create([
        'tournament_id' => $tournament->id,
        'group_size' => 4,
        'advance_per_group' => 1,
        'group_stage_format_id' => $swiss->id,
    ]);

    TournamentSwissSetting::query()->create([
        'tournament_id' => $tournament->id,
        'points_match_win' => 1.0,
        'points_match_tie' => 0.5,
        'points_game_win' => 0.0,
        'points_game_tie' => 0.0,
        'points_bye' => 1.0,
    ]);

    $this->getJson("/api/v1/tournaments/{$tournament->id}")
        ->assertOk()
        ->assertJsonPath('data.swiss_settings.total_rounds', 3)
        ->assertJsonPath('data.swiss_settings.initial_total_rounds', 3)
        ->assertJsonPath('data.swiss_settings.minimum_total_rounds', 3)
        ->assertJsonPath('data.swiss_settings.maximum_total_rounds', 8);
});

test('double-stage swiss round editing blocks values above the group-aware max', function () {
    $organizer = User::factory()->create();
    $single = TournamentFormat::query()->create(['name' => 'single_elimination']);
    $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
    $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);

    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'type_id' => $doubleStage->id,
        'format_id' => $single->id,
        'title' => 'Double Stage Swiss Limit Cup',
        'status' => 'ongoing',
        'max_players' => 7,
    ]);

    TournamentDoubleStageSetting::query()->create([
        'tournament_id' => $tournament->id,
        'group_size' => 4,
        'advance_per_group' => 1,
        'group_stage_format_id' => $swiss->id,
    ]);

    TournamentSwissSetting::query()->create([
        'tournament_id' => $tournament->id,
        'points_match_win' => 1.0,
        'points_match_tie' => 0.5,
        'points_game_win' => 0.0,
        'points_game_tie' => 0.0,
        'points_bye' => 1.0,
    ]);

    Sanctum::actingAs($organizer);

    $this->patchJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/settings", [
        'total_rounds' => 8,
    ])->assertOk()
        ->assertJsonPath('data.swiss_settings.total_rounds', 8)
        ->assertJsonPath('data.swiss_settings.minimum_total_rounds', 3)
        ->assertJsonPath('data.swiss_settings.maximum_total_rounds', 8);
});

function createCompletedSwissMatch(
    Tournament $tournament,
    TournamentRound $round,
    int $participant1Id,
    int $participant2Id
): TournamentMatch {
    return TournamentMatch::query()->create([
        'tournament_id' => $tournament->id,
        'round_id' => $round->id,
        'participant1_id' => $participant1Id,
        'participant2_id' => $participant2Id,
        'winner_player_id' => $participant1Id,
        'result' => 'p1',
        'status' => 'completed',
        'finished_at' => now(),
    ]);
}
