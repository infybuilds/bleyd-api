<?php

namespace Tests\Feature\Api\V1;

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
use Tests\TestCase;

class TournamentBracketGenerationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_swiss_generation_blocks_when_latest_round_is_incomplete(): void
    {
        $organizer = User::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $swiss->id,
            'title' => 'Swiss Gate Cup',
            'status' => 'ongoing',
        ]);

        $playerA = $this->createPlayer($tournament, $userA, groupNumber: 1, finalRank: 1);
        $playerB = $this->createPlayer($tournament, $userB, groupNumber: 1, finalRank: 2);

        $round1 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round1->id,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerB->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/generate-next-round")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['round']);
    }

    public function test_swiss_generation_uses_rematches_when_unique_pairings_are_exhausted(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(4)->create();

        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $swiss->id,
            'title' => 'Swiss Rematch Lock Cup',
            'status' => 'ongoing',
        ]);

        TournamentSwissSetting::query()->create([
            'tournament_id' => $tournament->id,
            'points_match_win' => 1.0,
            'points_match_tie' => 0.5,
            'points_game_win' => 0.0,
            'points_game_tie' => 0.0,
            'points_bye' => 1.0,
            'total_rounds' => 4,
            'initial_total_rounds' => 2,
        ]);

        $players = collect($users)->values()->map(
            fn (User $user, int $index): TournamentPlayer => $this->createPlayer(
                tournament: $tournament,
                user: $user,
                finalRank: $index + 1,
                score: 8 - $index,
                wins: 3 - $index
            )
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

        $round3 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 3,
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
        ]);

        $a = (int) $players[0]->id;
        $b = (int) $players[1]->id;
        $c = (int) $players[2]->id;
        $d = (int) $players[3]->id;

        $this->createCompletedSwissMatch($tournament, $round1, $a, $b);
        $this->createCompletedSwissMatch($tournament, $round1, $c, $d);
        $this->createCompletedSwissMatch($tournament, $round2, $a, $c);
        $this->createCompletedSwissMatch($tournament, $round2, $b, $d);
        $this->createCompletedSwissMatch($tournament, $round3, $a, $d);
        $this->createCompletedSwissMatch($tournament, $round3, $b, $c);

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/generate-next-round");

        $response->assertCreated()
            ->assertJsonPath('data.round.round_number', 4)
            ->assertJsonPath('data.round.bracket_type', 'swiss')
            ->assertJsonPath('data.meta.pairings_count', 2)
            ->assertJsonPath('data.meta.used_rematch_fallback', 1);

        $round4 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 4)
            ->where('bracket_type', 'swiss')
            ->firstOrFail();

        $round4Pairs = TournamentMatch::query()
            ->where('round_id', $round4->id)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->get()
            ->map(fn (TournamentMatch $match): string => $this->pairKey(
                (int) $match->participant1_id,
                (int) $match->participant2_id
            ))
            ->all();

        $this->assertSame([
            $this->pairKey((int) $players[0]->id, (int) $players[1]->id),
            $this->pairKey((int) $players[2]->id, (int) $players[3]->id),
        ], $round4Pairs);
    }

    public function test_swiss_generation_creates_next_round_without_duplicate_pairings(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(4)->create();

        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'format_id' => $swiss->id,
            'title' => 'Swiss Progression Cup',
            'status' => 'ongoing',
        ]);

        $players = collect($users)->values()->map(
            fn (User $user, int $index): TournamentPlayer => $this->createPlayer(
                tournament: $tournament,
                user: $user,
                groupNumber: 1,
                finalRank: $index + 1,
                score: 10 - $index,
                wins: 3 - $index
            )
        );

        $round1 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
        ]);

        $this->createCompletedSwissMatch(
            $tournament,
            $round1,
            (int) $players[0]->id,
            (int) $players[1]->id
        );
        $this->createCompletedSwissMatch(
            $tournament,
            $round1,
            (int) $players[2]->id,
            (int) $players[3]->id
        );

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/generate-next-round");

        $response->assertCreated()
            ->assertJsonPath('data.round.round_number', 2)
            ->assertJsonPath('data.round.bracket_type', 'swiss')
            ->assertJsonPath('data.meta.pairings_count', 2)
            ->assertJsonPath('data.meta.used_rematch_fallback', 0);

        $existingPairs = [
            $this->pairKey((int) $players[0]->id, (int) $players[1]->id),
            $this->pairKey((int) $players[2]->id, (int) $players[3]->id),
        ];

        $newRound = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', 2)
            ->firstOrFail();

        $newMatches = TournamentMatch::query()
            ->where('round_id', $newRound->id)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $newMatches);

        foreach ($newMatches as $match) {
            $pairKey = $this->pairKey((int) $match->participant1_id, (int) $match->participant2_id);
            $this->assertFalse(in_array($pairKey, $existingPairs, true));
        }
    }

    public function test_double_stage_finals_generation_blocks_while_group_stage_match_is_pending(): void
    {
        $organizer = User::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $single = TournamentFormat::query()->create(['name' => 'single_elimination']);
        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
        $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'type_id' => $doubleStage->id,
            'format_id' => $single->id,
            'title' => 'Double Stage Gate Cup',
            'status' => 'ongoing',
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
            'total_rounds' => 2,
            'initial_total_rounds' => 2,
        ]);

        $playerA = $this->createPlayer($tournament, $userA, groupNumber: 1, finalRank: 1);
        $playerB = $this->createPlayer($tournament, $userB, groupNumber: 1, finalRank: 2);

        $groupRound = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'group_name' => 'Group 1',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 1,
        ]);

        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $groupRound->id,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerB->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/double-stage/generate-finals")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['group_stage']);
    }

    public function test_double_stage_finals_generation_creates_finals_after_group_completion(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(4)->create();

        $single = TournamentFormat::query()->create(['name' => 'single_elimination']);
        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
        $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'type_id' => $doubleStage->id,
            'format_id' => $single->id,
            'title' => 'Double Stage Finals Cup',
            'status' => 'ongoing',
        ]);

        TournamentDoubleStageSetting::query()->create([
            'tournament_id' => $tournament->id,
            'group_size' => 4,
            'advance_per_group' => 1,
            'group_stage_format_id' => $swiss->id,
        ]);

        $group1Rank1 = $this->createPlayer($tournament, $users[0], groupNumber: 1, finalRank: 1, score: 9, wins: 3);
        $group1Rank2 = $this->createPlayer($tournament, $users[1], groupNumber: 1, finalRank: 2, score: 6, wins: 2);
        $group2Rank1 = $this->createPlayer($tournament, $users[2], groupNumber: 2, finalRank: 1, score: 8, wins: 3);
        $group2Rank2 = $this->createPlayer($tournament, $users[3], groupNumber: 2, finalRank: 2, score: 5, wins: 1);

        $groupRound1 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'group_name' => 'Group 1',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 1,
        ]);

        $groupRound2 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'group_name' => 'Group 2',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 2,
        ]);
        $groupRound3 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 2,
            'group_name' => 'Group 1',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 1,
        ]);
        $groupRound4 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 3,
            'group_name' => 'Group 2',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 2,
        ]);

        $this->createCompletedSwissMatch($tournament, $groupRound1, (int) $group1Rank1->id, (int) $group1Rank2->id);
        $this->createCompletedSwissMatch($tournament, $groupRound2, (int) $group2Rank1->id, (int) $group2Rank2->id);
        $this->createCompletedSwissMatch($tournament, $groupRound3, (int) $group1Rank1->id, (int) $group1Rank2->id);
        $this->createCompletedSwissMatch($tournament, $groupRound4, (int) $group2Rank1->id, (int) $group2Rank2->id);

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/double-stage/generate-finals");

        $response->assertCreated()
            ->assertJsonPath('data.rounds.0.bracket_type', 'single_elimination')
            ->assertJsonPath('data.rounds.0.round_number', 4)
            ->assertJsonPath('data.meta.finals_bracket_type', 'single_elimination')
            ->assertJsonPath('data.meta.finalists_count', 2)
            ->assertJsonPath('data.meta.bracket_size', 2);

        $response->assertJsonCount(1, 'data.rounds');
        $response->assertJsonCount(1, 'data.matches');

        $finalMatch = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereHas('round', function ($query): void {
                $query->whereNull('group_number')
                    ->where('bracket_type', 'single_elimination');
            })
            ->firstOrFail();

        $participantIds = [(int) $finalMatch->participant1_id, (int) $finalMatch->participant2_id];
        sort($participantIds);

        $expected = [(int) $group1Rank1->id, (int) $group2Rank1->id];
        sort($expected);

        $this->assertSame($expected, $participantIds);
    }

    public function test_double_stage_group_swiss_generation_uses_rematches_to_reach_configured_round_limit(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(7)->create();

        $single = TournamentFormat::query()->create(['name' => 'single_elimination']);
        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
        $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'type_id' => $doubleStage->id,
            'format_id' => $single->id,
            'title' => 'Double Stage Swiss Exhausted Pairings Cup',
            'status' => 'ongoing',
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
            'total_rounds' => 4,
            'initial_total_rounds' => 3,
        ]);

        $group1A = $this->createPlayer($tournament, $users[0], groupNumber: 1, finalRank: 1, score: 6, wins: 2);
        $group1B = $this->createPlayer($tournament, $users[1], groupNumber: 1, finalRank: 2, score: 4, wins: 1);
        $group1C = $this->createPlayer($tournament, $users[2], groupNumber: 1, finalRank: 3, score: 2, wins: 0);
        $group2A = $this->createPlayer($tournament, $users[3], groupNumber: 2, finalRank: 1, score: 7, wins: 3);
        $group2B = $this->createPlayer($tournament, $users[4], groupNumber: 2, finalRank: 2, score: 5, wins: 2);
        $group2C = $this->createPlayer($tournament, $users[5], groupNumber: 2, finalRank: 3, score: 3, wins: 1);
        $group2D = $this->createPlayer($tournament, $users[6], groupNumber: 2, finalRank: 4, score: 1, wins: 0);

        $group1Round1 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'group_name' => 'Group 1',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 1,
        ]);
        $group2Round1 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'group_name' => 'Group 2',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 2,
        ]);
        $group1Round2 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 2,
            'group_name' => 'Group 1',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 1,
        ]);
        $group2Round2 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 3,
            'group_name' => 'Group 2',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 2,
        ]);
        $group1Round3 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 4,
            'group_name' => 'Group 1',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 1,
        ]);
        $group2Round3 = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 5,
            'group_name' => 'Group 2',
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => 2,
        ]);

        $this->createCompletedSwissMatch($tournament, $group1Round1, (int) $group1A->id, (int) $group1B->id);
        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $group1Round1->id,
            'participant1_id' => $group1C->id,
            'participant2_id' => null,
            'winner_player_id' => $group1C->id,
            'result' => 'bye',
            'is_bye' => true,
            'match_number' => 2,
            'status' => 'completed',
            'finished_at' => now(),
        ]);
        $this->createCompletedSwissMatch($tournament, $group1Round2, (int) $group1A->id, (int) $group1C->id);
        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $group1Round2->id,
            'participant1_id' => $group1B->id,
            'participant2_id' => null,
            'winner_player_id' => $group1B->id,
            'result' => 'bye',
            'is_bye' => true,
            'match_number' => 2,
            'status' => 'completed',
            'finished_at' => now(),
        ]);
        $this->createCompletedSwissMatch($tournament, $group1Round3, (int) $group1B->id, (int) $group1C->id);
        TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $group1Round3->id,
            'participant1_id' => $group1A->id,
            'participant2_id' => null,
            'winner_player_id' => $group1A->id,
            'result' => 'bye',
            'is_bye' => true,
            'match_number' => 2,
            'status' => 'completed',
            'finished_at' => now(),
        ]);

        $this->createCompletedSwissMatch($tournament, $group2Round1, (int) $group2A->id, (int) $group2B->id);
        $this->createCompletedSwissMatch($tournament, $group2Round1, (int) $group2C->id, (int) $group2D->id);
        $this->createCompletedSwissMatch($tournament, $group2Round2, (int) $group2A->id, (int) $group2C->id);
        $this->createCompletedSwissMatch($tournament, $group2Round2, (int) $group2B->id, (int) $group2D->id);
        $this->createCompletedSwissMatch($tournament, $group2Round3, (int) $group2A->id, (int) $group2D->id);
        $this->createCompletedSwissMatch($tournament, $group2Round3, (int) $group2B->id, (int) $group2C->id);

        Sanctum::actingAs($organizer);

        $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/double-stage/generate-finals")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['group_stage']);

        $generated = app(\App\Services\Tournament\GenerateDoubleStageGroupSwissRoundService::class)
            ->handle($tournament->fresh(['type', 'doubleStageSettings.groupStageFormat', 'swissSettings']));

        $this->assertSame(2, $generated['meta']['groups_advanced']);
        $this->assertSame(2, $generated['meta']['groups_using_rematch_fallback']);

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

        $this->assertSame([1 => 4, 2 => 4], $roundCountsByGroup);

        $group1Round4 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('group_number', 1)
            ->where('bracket_type', 'swiss')
            ->orderByDesc('round_number')
            ->orderByDesc('id')
            ->firstOrFail();
        $group2Round4 = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('group_number', 2)
            ->where('bracket_type', 'swiss')
            ->orderByDesc('round_number')
            ->orderByDesc('id')
            ->firstOrFail();

        $group1Round4Pair = TournamentMatch::query()
            ->where('round_id', $group1Round4->id)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->firstOrFail();
        $group2Round4Pairs = TournamentMatch::query()
            ->where('round_id', $group2Round4->id)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->get();

        $group1HistoricalPairs = [
            $this->pairKey((int) $group1A->id, (int) $group1B->id),
            $this->pairKey((int) $group1A->id, (int) $group1C->id),
            $this->pairKey((int) $group1B->id, (int) $group1C->id),
        ];
        $group2HistoricalPairs = [
            $this->pairKey((int) $group2A->id, (int) $group2B->id),
            $this->pairKey((int) $group2A->id, (int) $group2C->id),
            $this->pairKey((int) $group2A->id, (int) $group2D->id),
            $this->pairKey((int) $group2B->id, (int) $group2C->id),
            $this->pairKey((int) $group2B->id, (int) $group2D->id),
            $this->pairKey((int) $group2C->id, (int) $group2D->id),
        ];

        $this->assertContains(
            $this->pairKey((int) $group1Round4Pair->participant1_id, (int) $group1Round4Pair->participant2_id),
            $group1HistoricalPairs
        );

        foreach ($group2Round4Pairs as $match) {
            $this->assertContains(
                $this->pairKey((int) $match->participant1_id, (int) $match->participant2_id),
                $group2HistoricalPairs
            );
        }
    }

    public function test_double_stage_start_generates_swiss_group_stage_rounds_before_finals(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(8)->create();

        $single = TournamentFormat::query()->create(['name' => 'single_elimination']);
        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
        $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'type_id' => $doubleStage->id,
            'format_id' => $single->id,
            'title' => 'Double Stage Swiss Start Cup',
            'status' => 'registration_closed',
        ]);

        TournamentDoubleStageSetting::query()->create([
            'tournament_id' => $tournament->id,
            'group_size' => 4,
            'advance_per_group' => 2,
            'group_stage_format_id' => $swiss->id,
        ]);

        foreach ($users as $index => $user) {
            $this->createPlayer($tournament, $user, seed: $index + 1);
        }

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/start");

        $response->assertCreated()
            ->assertJsonPath('data.tournament.status', 'ongoing')
            ->assertJsonPath('data.meta.mode', 'double_stage')
            ->assertJsonPath('data.meta.group_stage_format', 'swiss')
            ->assertJsonPath('data.meta.groups_created', 2)
            ->assertJsonCount(2, 'data.rounds')
            ->assertJsonCount(4, 'data.matches');

        $rounds = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->orderBy('group_number')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $rounds);
        $this->assertSame([1, 2], $rounds->pluck('group_number')->map(static fn (mixed $value): int => (int) $value)->all());
        $this->assertTrue($rounds->every(static fn (TournamentRound $round): bool => $round->bracket_type === 'swiss'));
        $this->assertTrue($rounds->every(static fn (TournamentRound $round): bool => (int) $round->round_number === 1));

        $this->assertDatabaseMissing('tournament_rounds', [
            'tournament_id' => $tournament->id,
            'bracket_type' => 'single_elimination',
        ]);

        $groupAssignments = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->pluck('group_number')
            ->all();

        $this->assertCount(8, array_filter($groupAssignments, static fn (mixed $value): bool => $value !== null));
    }

    public function test_double_stage_start_generates_round_robin_group_stage_rounds_before_finals(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(8)->create();

        $single = TournamentFormat::query()->create(['name' => 'single_elimination']);
        $roundRobin = TournamentFormat::query()->create(['name' => 'round_robin']);
        $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'type_id' => $doubleStage->id,
            'format_id' => $single->id,
            'title' => 'Double Stage Round Robin Start Cup',
            'status' => 'registration_closed',
        ]);

        TournamentDoubleStageSetting::query()->create([
            'tournament_id' => $tournament->id,
            'group_size' => 4,
            'advance_per_group' => 2,
            'group_stage_format_id' => $roundRobin->id,
        ]);

        foreach ($users as $index => $user) {
            $this->createPlayer($tournament, $user, seed: $index + 1);
        }

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/start");

        $response->assertCreated()
            ->assertJsonPath('data.meta.group_stage_format', 'round_robin')
            ->assertJsonPath('data.meta.groups_created', 2)
            ->assertJsonCount(6, 'data.rounds')
            ->assertJsonCount(12, 'data.matches');

        $this->assertDatabaseMissing('tournament_rounds', [
            'tournament_id' => $tournament->id,
            'bracket_type' => 'single_elimination',
        ]);
    }

    public function test_double_stage_group_stage_reporting_updates_group_local_ranks(): void
    {
        $organizer = User::factory()->create();
        $users = User::factory()->count(4)->create();

        $single = TournamentFormat::query()->create(['name' => 'single_elimination']);
        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
        $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'type_id' => $doubleStage->id,
            'format_id' => $single->id,
            'title' => 'Double Stage Group Rank Cup',
            'status' => 'registration_closed',
        ]);

        TournamentDoubleStageSetting::query()->create([
            'tournament_id' => $tournament->id,
            'group_size' => 2,
            'advance_per_group' => 1,
            'group_stage_format_id' => $swiss->id,
        ]);

        foreach ($users as $index => $user) {
            $this->createPlayer($tournament, $user, seed: $index + 1);
        }

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/start")->assertCreated();

        $matches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->with('round:id,group_number')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $matches);

        foreach ($matches as $match) {
            $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}/report-result", [
                'result' => 'p1',
                'participant1_score' => 2,
                'participant2_score' => 0,
            ])->assertOk();
        }

        $playersByGroup = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->orderBy('group_number')
            ->orderBy('seed')
            ->get()
            ->groupBy('group_number');

        $this->assertCount(2, $playersByGroup);

        foreach ($playersByGroup as $groupPlayers) {
            $orderedRanks = $groupPlayers
                ->pluck('final_rank')
                ->map(static fn (mixed $value): int => (int) $value)
                ->sort()
                ->values()
                ->all();

            $this->assertSame([1, 2], $orderedRanks);
        }
    }

    private function createPlayer(
        Tournament $tournament,
        User $user,
        ?int $groupNumber = null,
        ?int $finalRank = null,
        ?float $score = null,
        int $wins = 0,
        ?int $seed = null,
    ): TournamentPlayer {
        return TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $user->id,
            'status' => 'active',
            'group_number' => $groupNumber,
            'final_rank' => $finalRank,
            'score' => $score,
            'wins' => $wins,
            'seed' => $seed,
        ]);
    }

    private function createCompletedSwissMatch(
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

    private function pairKey(int $a, int $b): string
    {
        return $a < $b ? "{$a}:{$b}" : "{$b}:{$a}";
    }
}
