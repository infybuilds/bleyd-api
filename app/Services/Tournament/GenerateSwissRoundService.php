<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use App\Models\TournamentSwissSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GenerateSwissRoundService
{
    public function __construct(
        private readonly SwissRoundsConfigService $swissRoundsConfigService,
    ) {}

    /**
     * @return array{
     *     round: TournamentRound,
     *     matches: Collection<int, TournamentMatch>,
     *     meta: array<string, int|null>
     * }
     */
    public function handle(Tournament $tournament): array
    {
        $tournamentFormat = $this->resolveTournamentFormatKey($tournament);
        if ($tournamentFormat !== 'swiss' && $tournamentFormat !== 'double_stage') {
            throw ValidationException::withMessages([
                'format' => ['Swiss round generation is only available for swiss and double stage tournaments.'],
            ]);
        }

        if ($tournament->status !== 'ongoing') {
            throw ValidationException::withMessages([
                'tournament_status' => ['Swiss rounds can only be generated while the tournament is ongoing.'],
            ]);
        }

        return DB::transaction(function () use ($tournament): array {
            $lockedTournament = Tournament::query()
                ->whereKey($tournament->id)
                ->with(['format', 'registration', 'swissSettings'])
                ->lockForUpdate()
                ->firstOrFail();

            $latestSwissRound = TournamentRound::query()
                ->where('tournament_id', $lockedTournament->id)
                ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
                ->orderByDesc('round_number')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            $settings = TournamentSwissSetting::query()
                ->where('tournament_id', $lockedTournament->id)
                ->lockForUpdate()
                ->first();
            $swissConfig = $this->swissRoundsConfigService->resolve($lockedTournament, $settings);
            $hasStoredRoundLimit = $settings instanceof TournamentSwissSetting
                && $settings->total_rounds !== null;

            if (! $latestSwissRound) {
                $settings = $this->persistSwissRoundConfigIfMissing($lockedTournament, $settings, $swissConfig);
                $hasStoredRoundLimit = true;
                $swissConfig = $this->swissRoundsConfigService->resolve($lockedTournament, $settings);
            }

            if (
                $latestSwissRound
                && $hasStoredRoundLimit
                && (int) $latestSwissRound->round_number >= $swissConfig['total_rounds']
            ) {
                throw ValidationException::withMessages([
                    'total_rounds' => ['Swiss round limit reached. Increase total rounds before generating another round.'],
                ]);
            }

            if ($latestSwissRound && $this->roundHasIncompleteMatches($latestSwissRound)) {
                throw ValidationException::withMessages([
                    'round' => ['Cannot generate the next swiss round until the current round is complete.'],
                ]);
            }

            $players = $this->resolveSwissPlayers($lockedTournament);
            if ($players->count() < 2) {
                throw ValidationException::withMessages([
                    'players' => [($lockedTournament->registration?->require_check_in ?? false)
                        ? 'At least two checked-in active players are required to generate a swiss round.'
                        : 'At least two active players are required to generate a swiss round.'],
                ]);
            }

            $historicalPairs = $this->resolveHistoricalSwissPairs($lockedTournament);

            $byePlayerId = null;
            if ($players->count() % 2 === 1) {
                $byePlayerId = $this->resolveByePlayerId($lockedTournament, $players);
                $players = $players->reject(fn (int $playerId): bool => $playerId === $byePlayerId)->values();
            }

            $usedRematchFallback = false;
            $pairings = $this->buildNonRematchPairs($players->all(), $historicalPairs);
            if ($pairings === null) {
                $pairings = $this->buildStandingsOrderPairs($players->all());
                $usedRematchFallback = true;
            }

            $round = TournamentRound::query()->create([
                'tournament_id' => $lockedTournament->id,
                'round_number' => $latestSwissRound ? ((int) $latestSwissRound->round_number + 1) : 1,
                'bracket' => 'upper',
                'bracket_type' => 'swiss',
            ]);

            $createdMatches = new EloquentCollection;
            $matchNumber = 1;

            foreach ($pairings as [$participant1Id, $participant2Id]) {
                $createdMatches->push(TournamentMatch::query()->create([
                    'tournament_id' => $lockedTournament->id,
                    'round_id' => $round->id,
                    'participant1_id' => $participant1Id,
                    'participant2_id' => $participant2Id,
                    'match_number' => $matchNumber++,
                    'status' => 'pending',
                ]));
            }

            if ($byePlayerId !== null) {
                $createdMatches->push(TournamentMatch::query()->create([
                    'tournament_id' => $lockedTournament->id,
                    'round_id' => $round->id,
                    'participant1_id' => $byePlayerId,
                    'participant2_id' => null,
                    'winner_player_id' => $byePlayerId,
                    'result' => 'bye',
                    'is_bye' => true,
                    'match_number' => $matchNumber,
                    'status' => 'completed',
                    'finished_at' => now(),
                ]));
            }

            $createdMatches->load(['round', 'participant1', 'participant2', 'winnerPlayer']);
            $round->loadCount('matches');

            return [
                'round' => $round,
                'matches' => $createdMatches,
                'meta' => [
                    'pairings_count' => count($pairings),
                    'bye_player_id' => $byePlayerId,
                    'configured_total_rounds' => $swissConfig['total_rounds'],
                    'used_rematch_fallback' => $usedRematchFallback ? 1 : 0,
                ],
            ];
        });
    }

    /**
     * @param  array{
     *     total_rounds: int,
     *     initial_total_rounds: int,
     *     minimum_total_rounds: int,
     *     maximum_total_rounds: int
     * }  $config
     */
    private function persistSwissRoundConfigIfMissing(
        Tournament $tournament,
        ?TournamentSwissSetting $settings,
        array $config
    ): TournamentSwissSetting {
        if (
            $settings instanceof TournamentSwissSetting
            && $settings->total_rounds !== null
            && $settings->initial_total_rounds !== null
        ) {
            return $settings;
        }

        return TournamentSwissSetting::query()->updateOrCreate(
            ['tournament_id' => (int) $tournament->id],
            [
                'points_match_win' => $settings?->points_match_win ?? 1.0,
                'points_match_tie' => $settings?->points_match_tie ?? 0.5,
                'points_game_win' => $settings?->points_game_win ?? 0.0,
                'points_game_tie' => $settings?->points_game_tie ?? 0.0,
                'points_bye' => $settings?->points_bye ?? 1.0,
                'total_rounds' => $settings?->total_rounds ?? $config['total_rounds'],
                'initial_total_rounds' => $settings?->initial_total_rounds ?? $config['initial_total_rounds'],
            ]
        );
    }

    private function roundHasIncompleteMatches(TournamentRound $round): bool
    {
        return TournamentMatch::query()
            ->where('round_id', $round->id)
            ->where('status', '!=', 'completed')
            ->exists();
    }

    /**
     * @return Collection<int, int>
     */
    private function resolveSwissPlayers(Tournament $tournament): Collection
    {
        return $tournament->players()
            ->where('status', 'active')
            ->when(
                (bool) ($tournament->registration?->require_check_in ?? false),
                fn ($query) => $query->whereNotNull('checked_in_at')
            )
            ->orderByDesc('score')
            ->orderByDesc('wins')
            ->orderBy('id')
            ->pluck('id');
    }

    /**
     * @return array<string, true>
     */
    private function resolveHistoricalSwissPairs(Tournament $tournament): array
    {
        $pairs = [];

        TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->whereHas('round', function (Builder $query): void {
                $query->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss']);
            })
            ->select(['id', 'participant1_id', 'participant2_id'])
            ->orderBy('id')
            ->chunkById(500, function (Collection $chunk) use (&$pairs): void {
                foreach ($chunk as $match) {
                    $key = $this->pairKey((int) $match->participant1_id, (int) $match->participant2_id);
                    $pairs[$key] = true;
                }
            });

        return $pairs;
    }

    private function resolveByePlayerId(Tournament $tournament, Collection $orderedPlayerIds): int
    {
        $eligible = $orderedPlayerIds->reverse()->values();

        foreach ($eligible as $playerId) {
            $hasBye = TournamentMatch::query()
                ->where('tournament_id', $tournament->id)
                ->where('participant1_id', $playerId)
                ->where(function (Builder $query): void {
                    $query->where('is_bye', true)
                        ->orWhere('result', 'bye');
                })
                ->whereHas('round', function (Builder $query): void {
                    $query->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss']);
                })
                ->exists();

            if (! $hasBye) {
                return (int) $playerId;
            }
        }

        return (int) $eligible->last();
    }

    /**
     * @param  array<int, int>  $playerIds
     * @param  array<string, true>  $blockedPairs
     * @return array<int, array{0: int, 1: int}>|null
     */
    private function buildNonRematchPairs(array $playerIds, array $blockedPairs): ?array
    {
        if ($playerIds === []) {
            return [];
        }

        $first = array_shift($playerIds);
        if ($first === null) {
            return [];
        }

        foreach ($playerIds as $idx => $candidate) {
            if (isset($blockedPairs[$this->pairKey($first, $candidate)])) {
                continue;
            }

            $remaining = $playerIds;
            unset($remaining[$idx]);
            $remaining = array_values($remaining);

            $tail = $this->buildNonRematchPairs($remaining, $blockedPairs);
            if ($tail !== null) {
                array_unshift($tail, [$first, $candidate]);

                return $tail;
            }
        }

        return null;
    }

    /**
     * @param  array<int, int>  $playerIds
     * @return array<int, array{0: int, 1: int}>
     */
    private function buildStandingsOrderPairs(array $playerIds): array
    {
        $pairs = [];

        for ($i = 0; $i < count($playerIds); $i += 2) {
            $pairs[] = [$playerIds[$i], $playerIds[$i + 1]];
        }

        return $pairs;
    }

    private function pairKey(int $a, int $b): string
    {
        return $a < $b ? "{$a}:{$b}" : "{$b}:{$a}";
    }

    private function resolveTournamentFormatKey(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('format')) {
            return $this->normalizeFormatKey($tournament->format?->name);
        }

        $name = $tournament->format()->value('name');

        return $this->normalizeFormatKey(is_string($name) ? $name : null);
    }

    private function normalizeFormatKey(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $normalized = strtolower(trim($value));
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized);

        return $normalized ?: null;
    }
}
