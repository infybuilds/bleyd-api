<?php

namespace Tests\Feature\Tournament;

use App\Models\OrganizerGrant;
use App\Models\Tournament;
use App\Models\TournamentFormat;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use App\Models\TournamentType;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

abstract class TournamentFlowTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
    }

    /**
     * Create a user with the organizer role and an active OrganizerGrant.
     */
    protected function createOrganizerWithGrant(): User
    {
        Role::findOrCreate('organizer', 'sanctum');
        $user = User::factory()->create();
        $user->assignRole('organizer');

        OrganizerGrant::query()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'valid_until' => now()->addDays(365)->toDateString(),
            'last_renewed_at' => now(),
            'free_tournament_creations_remaining' => 5,
        ]);

        Wallet::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['balance_bz_minor' => 2000]
        );

        return $user;
    }

    /**
     * Create N regular player users (not organizers).
     *
     * @return User[]
     */
    protected function createPlayers(int $count): array
    {
        return User::factory()->count($count)->create()->all();
    }

    /**
     * Resolve or create a TournamentFormat by name.
     */
    protected function resolveFormat(string $formatName): TournamentFormat
    {
        return TournamentFormat::query()->firstOrCreate(['name' => $formatName]);
    }

    /**
     * Resolve or create a TournamentType by name.
     */
    protected function resolveType(string $typeName): TournamentType
    {
        return TournamentType::query()->firstOrCreate(['name' => $typeName]);
    }

    /**
     * Create a tournament. The organizer must already be authenticated (Sanctum::actingAs).
     *
     * @param  array<string, mixed>  $extra
     */
    protected function createTournament(User $organizer, string $formatName, ?string $typeName = null, array $extra = []): Tournament
    {
        $resolvedTypeName = $typeName ?? 'single_stage';

        $this->resolveFormat($formatName);
        $this->resolveType($resolvedTypeName);

        Sanctum::actingAs($organizer);

        $payload = array_merge([
            'title' => "Test Tournament [{$formatName}]",
            'format_name' => $formatName,
            'type_name' => $resolvedTypeName,
            'status' => 'draft',
        ], $extra);

        $response = $this->postJson('/api/v1/tournaments', $payload);
        $response->assertCreated();

        $id = $response->json('data.id');

        return Tournament::query()->findOrFail($id);
    }

    /**
     * Create a double-stage tournament with settings record.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function createDoubleStageTournament(
        User $organizer,
        string $groupFormatName,
        string $finalsFormatName,
        int $groupSize,
        int $advancePerGroup,
        array $extra = []
    ): Tournament {
        $this->resolveFormat($groupFormatName);

        $extra = array_merge([
            'double_stage_group_format_name' => $groupFormatName,
            'double_stage_group_size' => $groupSize,
            'double_stage_advance_per_group' => $advancePerGroup,
        ], $extra);

        return $this->createTournament($organizer, $finalsFormatName, 'double_stage', $extra);
    }

    /**
     * Open tournament registration.
     */
    protected function openRegistration(Tournament $tournament, User $organizer): void
    {
        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'registration_open'])
            ->assertOk();
    }

    /**
     * Close tournament registration.
     */
    protected function closeRegistration(Tournament $tournament, User $organizer): void
    {
        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['status' => 'registration_closed'])
            ->assertOk();
    }

    /**
     * Register an array of Users as tournament players (organizer adds them).
     * Returns TournamentPlayer models.
     *
     * @param  User[]  $users
     * @return TournamentPlayer[]
     */
    protected function registerPlayers(Tournament $tournament, array $users, User $organizer): array
    {
        Sanctum::actingAs($organizer);
        $players = [];

        $sync = app(PlayerProfileSyncService::class);

        foreach ($users as $user) {
            $profile = $sync->ensureAccountProfileFor($user);

            $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [
                'user_id' => $profile->id,
                'status' => 'active',
            ]);
            $response->assertCreated();
            $players[] = TournamentPlayer::query()->findOrFail($response->json('data.id'));
        }

        return $players;
    }

    /**
     * Check in all players by patching status to active.
     *
     * @param  TournamentPlayer[]  $players
     */
    protected function checkInPlayers(Tournament $tournament, array $players, User $organizer): void
    {
        Sanctum::actingAs($organizer);

        foreach ($players as $player) {
            $this->patchJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}", [
                'status' => 'active',
                'check_in' => true,
            ])->assertOk();
        }
    }

    /**
     * Start the tournament. Returns the decoded response data array.
     *
     * @return array<string, mixed>
     */
    protected function startTournament(Tournament $tournament, User $organizer): array
    {
        Sanctum::actingAs($organizer);
        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/start");
        $response->assertCreated();

        return $response->json('data');
    }

    /**
     * Mark a player as inactive.
     */
    protected function markPlayerInactive(Tournament $tournament, TournamentPlayer $player, User $organizer): void
    {
        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}", [
            'status' => 'inactive',
        ])->assertOk();
    }

    /**
     * Report a single match result. Defaults to p1 winning.
     */
    protected function reportMatch(Tournament $tournament, TournamentMatch $match, User $organizer, string $result = 'p1'): void
    {
        Sanctum::actingAs($organizer);

        $payload = ['result' => $result];

        if ($result !== 'bye') {
            $payload['participant1_score'] = $result === 'p1' ? 2 : 1;
            $payload['participant2_score'] = $result === 'p2' ? 2 : 1;
            if ($result === 'draw') {
                $payload['participant1_score'] = 1;
                $payload['participant2_score'] = 1;
            }
        }

        $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$match->id}/report-result", $payload)
            ->assertOk();
    }

    /**
     * Report all non-bye pending matches in a given round, alternating p1/p2 wins.
     */
    protected function reportAllMatchesInRound(Tournament $tournament, TournamentRound $round, User $organizer): void
    {
        $matches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_id', $round->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('id')
            ->get();

        foreach ($matches as $match) {
            $this->reportMatch($tournament, $match, $organizer, 'p1');
        }
    }

    /**
     * Resolve the Swiss round that should come "next" after the current round reports.
     *
     * Since match reporting now auto-advances Swiss tournaments, this helper first
     * looks for an already-generated next round in the database. When none is
     * present yet (round-limit reached, or tournament not auto-advanced for some
     * reason) it falls back to the manual endpoint as a safety valve.
     *
     * @return array<string, mixed>
     */
    protected function generateSwissNextRound(Tournament $tournament, User $organizer): array
    {
        $latest = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
            ->whereNull('group_number')
            ->orderByDesc('round_number')
            ->first();

        $autoAdvanced = $latest && TournamentMatch::query()
            ->where('round_id', $latest->id)
            ->where('status', '!=', 'completed')
            ->exists();

        if ($autoAdvanced && $latest) {
            $pairings = (int) TournamentMatch::query()
                ->where('round_id', $latest->id)
                ->where('is_bye', false)
                ->count();

            return [
                'round' => [
                    'id' => $latest->id,
                    'round_number' => $latest->round_number,
                    'bracket_type' => $latest->bracket_type,
                ],
                'matches' => [],
                'meta' => ['pairings_count' => $pairings],
            ];
        }

        Sanctum::actingAs($organizer);
        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/swiss/generate-next-round");
        $response->assertCreated();

        return $response->json('data');
    }

    /**
     * Generate double-stage finals. Returns response data.
     *
     * @return array<string, mixed>
     */
    protected function generateDoubleStageFinals(Tournament $tournament, User $organizer): array
    {
        $existingFinalsRounds = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->whereRaw(
                "LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) in (?, ?)",
                ['single_elimination', 'double_elimination']
            )
            ->orderBy('round_number')
            ->orderBy('id')
            ->get();

        if ($existingFinalsRounds->isNotEmpty()) {
            $roundIds = $existingFinalsRounds->pluck('id');
            $matches = TournamentMatch::query()
                ->whereIn('round_id', $roundIds)
                ->orderBy('round_id')
                ->orderBy('match_number')
                ->orderBy('id')
                ->get();
            $advancePerGroup = max(1, (int) ($tournament->doubleStageSettings()->value('advance_per_group') ?? 1));
            $finalistsCount = (int) TournamentPlayer::query()
                ->where('tournament_id', $tournament->id)
                ->where('status', 'active')
                ->whereNotNull('group_number')
                ->whereNotNull('final_rank')
                ->where('final_rank', '<=', $advancePerGroup)
                ->count();
            $bracketSize = 1;
            while ($bracketSize < max(2, $finalistsCount)) {
                $bracketSize *= 2;
            }

            return [
                'rounds' => $existingFinalsRounds
                    ->map(fn (TournamentRound $round): array => [
                        'id' => $round->id,
                        'round_number' => $round->round_number,
                        'bracket_type' => $round->bracket_type,
                    ])
                    ->all(),
                'matches' => $matches
                    ->map(fn (TournamentMatch $match): array => [
                        'id' => $match->id,
                        'round_id' => $match->round_id,
                        'match_number' => $match->match_number,
                    ])
                    ->all(),
                'meta' => [
                    'finalists_count' => $finalistsCount,
                    'finals_bracket_type' => (string) $existingFinalsRounds->first()->bracket_type,
                    'bracket_size' => $bracketSize,
                    'rounds_created' => $existingFinalsRounds->count(),
                    'matches_created' => $matches->count(),
                ],
            ];
        }

        Sanctum::actingAs($organizer);
        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/double-stage/generate-finals");
        $response->assertCreated();

        return $response->json('data');
    }

    /**
     * Patch tournament status to completed.
     */
    protected function completeTournament(Tournament $tournament, User $organizer): void
    {
        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');
    }

    /**
     * Set group_number on an array of players (organizer PATCH).
     * Also sets final_rank and score for finalists resolution.
     *
     * @param  TournamentPlayer[]  $players
     */
    protected function assignGroupNumbers(Tournament $tournament, array $players, User $organizer, int $groupNumber, int $startRank = 1): void
    {
        Sanctum::actingAs($organizer);

        foreach ($players as $index => $player) {
            $this->patchJson("/api/v1/tournaments/{$tournament->id}/players/{$player->id}", [
                'group_number' => $groupNumber,
                'final_rank' => $startRank + $index,
                'score' => (float) (count($players) - $index),
                'wins' => count($players) - $index - 1,
            ])->assertOk();
        }
    }

    /**
     * Create a group-stage round with matches directly via models.
     * Uses round_robin bracket_type for the group stage.
     * Requires players to already have group_number set.
     *
     * @param  TournamentPlayer[]  $groupPlayers
     */
    protected function createGroupStageRoundRobinMatches(
        Tournament $tournament,
        int $groupNumber,
        array $groupPlayers,
        string $bracketType = 'round_robin'
    ): TournamentRound {
        $nextRoundNumber = (int) TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->max('round_number') + 1;

        $round = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => $nextRoundNumber,
            'group_name' => "Group {$groupNumber}",
            'bracket' => 'upper',
            'bracket_type' => $bracketType,
            'group_number' => $groupNumber,
        ]);

        $matchNumber = 1;
        $playerCount = count($groupPlayers);

        for ($i = 0; $i < $playerCount; $i++) {
            for ($j = $i + 1; $j < $playerCount; $j++) {
                TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_id' => $round->id,
                    'participant1_id' => $groupPlayers[$i]->id,
                    'participant2_id' => $groupPlayers[$j]->id,
                    'match_number' => $matchNumber++,
                    'status' => 'pending',
                ]);
            }
        }

        return $round;
    }

    /**
     * Create a single group-stage Swiss round (all active-player pairings) directly via models.
     * For use in double-stage Swiss group stages where Swiss round generation is needed per group.
     *
     * @param  TournamentPlayer[]  $groupPlayers
     */
    protected function createGroupStageSwissRound(
        Tournament $tournament,
        int $groupNumber,
        array $groupPlayers
    ): TournamentRound {
        $nextRoundNumber = (int) TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->max('round_number') + 1;

        $round = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => $nextRoundNumber,
            'group_name' => "Group {$groupNumber}",
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => $groupNumber,
        ]);

        $matchNumber = 1;
        $playerCount = count($groupPlayers);

        for ($i = 0; $i < $playerCount; $i += 2) {
            if (! isset($groupPlayers[$i + 1])) {
                // bye
                TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_id' => $round->id,
                    'participant1_id' => $groupPlayers[$i]->id,
                    'participant2_id' => null,
                    'winner_player_id' => $groupPlayers[$i]->id,
                    'result' => 'bye',
                    'is_bye' => true,
                    'match_number' => $matchNumber++,
                    'status' => 'completed',
                    'finished_at' => now(),
                ]);
            } else {
                TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_id' => $round->id,
                    'participant1_id' => $groupPlayers[$i]->id,
                    'participant2_id' => $groupPlayers[$i + 1]->id,
                    'match_number' => $matchNumber++,
                    'status' => 'pending',
                ]);
            }
        }

        return $round;
    }

    /**
     * Count pending non-bye matches for a tournament.
     */
    protected function countPendingMatches(Tournament $tournament): int
    {
        return TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->count();
    }

    /**
     * Get all rounds for a tournament ordered by round_number.
     *
     * @return TournamentRound[]
     */
    protected function getRounds(Tournament $tournament): array
    {
        return TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->orderBy('round_number')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Create round 1 for every group then let the match-report auto-advance loop
     * fill in subsequent Swiss rounds up to the group-size round limit.
     *
     * @param  array<int, TournamentPlayer[]>  $groupsPlayers  keyed by group number
     */
    protected function playDoubleStageSwissGroupStageUntilLimit(
        Tournament $tournament,
        array $groupsPlayers,
        User $organizer
    ): void {
        foreach ($groupsPlayers as $groupNumber => $groupPlayers) {
            $this->createGroupStageSwissRound($tournament, (int) $groupNumber, $groupPlayers);
        }

        $this->reportAllRoundsToCompletion($tournament, $organizer);
    }

    /**
     * Resolve the first finals round for a double-stage finals bracket, ordered by round_number.
     */
    protected function firstFinalsRound(Tournament $tournament, string $bracketType): TournamentRound
    {
        return TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->where('bracket_type', $bracketType)
            ->orderBy('round_number')
            ->orderBy('id')
            ->firstOrFail();
    }

    /**
     * Report every pending non-bye match in every round, one round at a time.
     * Useful for walking through the full bracket of small elimination tournaments.
     */
    protected function reportAllRoundsToCompletion(Tournament $tournament, User $organizer): void
    {
        $maxIterations = 500;
        $i = 0;

        while ($this->countPendingMatches($tournament) > 0 && $i < $maxIterations) {
            $round = TournamentRound::query()
                ->where('tournament_id', $tournament->id)
                ->whereHas('matches', function ($q): void {
                    $q->where('status', 'pending')
                        ->where('is_bye', false)
                        ->whereNotNull('participant1_id')
                        ->whereNotNull('participant2_id');
                })
                ->orderBy('round_number')
                ->first();

            if (! $round) {
                break;
            }

            $this->reportAllMatchesInRound($tournament, $round, $organizer);
            $i++;
        }
    }
}
