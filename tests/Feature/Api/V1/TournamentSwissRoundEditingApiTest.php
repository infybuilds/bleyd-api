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

test('increasing completed swiss round limit immediately creates the next pending round', function () {
    $organizer = User::factory()->create();
    $users = User::factory()->count(4)->create();
    $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'format_id' => $swiss->id,
        'title' => 'Swiss Immediate Extension Cup',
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

    $players = collect($users)->values()->map(
        fn (User $user, int $index): TournamentPlayer => createSwissEditingPlayer($tournament, $user, $index + 1)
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

    createCompletedSwissMatch($tournament, $round1, (int) $players[0]->id, (int) $players[1]->id);
    createCompletedSwissMatch($tournament, $round1, (int) $players[2]->id, (int) $players[3]->id);
    createCompletedSwissMatch($tournament, $round2, (int) $players[0]->id, (int) $players[2]->id);
    createCompletedSwissMatch($tournament, $round2, (int) $players[1]->id, (int) $players[3]->id);

    Sanctum::actingAs($organizer);

    $this->patchJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/settings", [
        'total_rounds' => 3,
    ])->assertOk()
        ->assertJsonPath('data.swiss_settings.total_rounds', 3);

    $createdRound = TournamentRound::query()
        ->where('tournament_id', $tournament->id)
        ->whereNull('group_number')
        ->where('bracket_type', 'swiss')
        ->where('round_number', 3)
        ->firstOrFail();

    expect(TournamentMatch::query()
        ->where('round_id', $createdRound->id)
        ->where('status', 'pending')
        ->count())->toBe(2);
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

test('increasing completed double-stage swiss limit immediately creates the next group round', function () {
    $organizer = User::factory()->create();
    $users = User::factory()->count(8)->create();
    $single = TournamentFormat::query()->create(['name' => 'single_elimination']);
    $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
    $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);

    $tournament = Tournament::query()->create([
        'organizer_user_id' => $organizer->id,
        'type_id' => $doubleStage->id,
        'format_id' => $single->id,
        'title' => 'Double Stage Swiss Immediate Extension Cup',
        'status' => 'ongoing',
    ]);

    TournamentDoubleStageSetting::query()->create([
        'tournament_id' => $tournament->id,
        'group_size' => 4,
        'advance_per_group' => 2,
        'group_stage_format_id' => $swiss->id,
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

    $players = collect($users)->values()->map(function (User $user, int $index) use ($tournament): TournamentPlayer {
        return createSwissEditingPlayer(
            tournament: $tournament,
            user: $user,
            seed: $index + 1,
            groupNumber: $index < 4 ? 1 : 2,
        );
    });

    foreach ([1, 2] as $groupNumber) {
        $offset = ($groupNumber - 1) * 4;
        $round1 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => $groupNumber === 1 ? 1 : 2,
            'group_name' => "Group {$groupNumber}",
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => $groupNumber,
        ]);
        $round2 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => $groupNumber === 1 ? 3 : 4,
            'group_name' => "Group {$groupNumber}",
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => $groupNumber,
        ]);
        $round3 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => $groupNumber === 1 ? 5 : 6,
            'group_name' => "Group {$groupNumber}",
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => $groupNumber,
        ]);

        createCompletedSwissMatch($tournament, $round1, (int) $players[$offset]->id, (int) $players[$offset + 1]->id);
        createCompletedSwissMatch($tournament, $round1, (int) $players[$offset + 2]->id, (int) $players[$offset + 3]->id);
        createCompletedSwissMatch($tournament, $round2, (int) $players[$offset]->id, (int) $players[$offset + 2]->id);
        createCompletedSwissMatch($tournament, $round2, (int) $players[$offset + 1]->id, (int) $players[$offset + 3]->id);
        createCompletedSwissMatch($tournament, $round3, (int) $players[$offset]->id, (int) $players[$offset + 3]->id);
        createCompletedSwissMatch($tournament, $round3, (int) $players[$offset + 1]->id, (int) $players[$offset + 2]->id);
    }

    Sanctum::actingAs($organizer);

    $this->patchJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/settings", [
        'total_rounds' => 4,
    ])->assertOk()
        ->assertJsonPath('data.swiss_settings.total_rounds', 4);

    $roundCountsByGroup = TournamentRound::query()
        ->where('tournament_id', $tournament->id)
        ->whereNotNull('group_number')
        ->where('bracket_type', 'swiss')
        ->selectRaw('group_number, COUNT(*) as rounds_count')
        ->groupBy('group_number')
        ->orderBy('group_number')
        ->pluck('rounds_count', 'group_number')
        ->map(static fn (mixed $count): int => (int) $count)
        ->all();

    expect($roundCountsByGroup)->toBe([1 => 4, 2 => 4]);

    foreach ([1, 2] as $groupNumber) {
        $latestGroupRound = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('group_number', $groupNumber)
            ->where('bracket_type', 'swiss')
            ->orderByDesc('round_number')
            ->orderByDesc('id')
            ->firstOrFail();

        expect(TournamentMatch::query()
            ->where('round_id', $latestGroupRound->id)
            ->where('status', 'pending')
            ->count())->toBe(2);
    }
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

function createSwissEditingPlayer(
    Tournament $tournament,
    User $user,
    int $seed,
    ?int $groupNumber = null
): TournamentPlayer {
    return TournamentPlayer::query()->create([
        'tournament_id' => $tournament->id,
        'user_id' => $user->id,
        'status' => 'active',
        'seed' => $seed,
        'group_number' => $groupNumber,
    ]);
}
