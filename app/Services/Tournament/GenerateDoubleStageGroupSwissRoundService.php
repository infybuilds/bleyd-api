<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GenerateDoubleStageGroupSwissRoundService
{
    public function __construct(
        private readonly SwissRoundsConfigService $swissRoundsConfigService,
    ) {}

    /**
     * Generate the next Swiss round for every double-stage group that still has
     * rounds remaining. Intended to be called internally by the auto-advance
     * trigger in ReportTournamentMatchResultService after all groups have
     * completed their latest round.
     *
     * @return array{
     *     rounds: EloquentCollection<int, TournamentRound>,
     *     matches: EloquentCollection<int, TournamentMatch>,
     *     meta: array<string, mixed>
     * }
     */
    public function handle(Tournament $tournament): array
    {
        if ($this->resolveTournamentTypeKey($tournament) !== 'double_stage') {
            throw ValidationException::withMessages([
                'type' => ['Double-stage group rounds can only be generated for double-stage tournaments.'],
            ]);
        }

        if ($this->resolveDoubleStageGroupStageFormatKey($tournament) !== 'swiss') {
            throw ValidationException::withMessages([
                'group_stage_format' => ['Group Swiss round generation requires a swiss group stage.'],
            ]);
        }

        if ($tournament->status !== 'ongoing') {
            throw ValidationException::withMessages([
                'tournament_status' => ['Group Swiss rounds can only be generated while the tournament is ongoing.'],
            ]);
        }

        return DB::transaction(function () use ($tournament): array {
            $lockedTournament = Tournament::query()
                ->whereKey($tournament->id)
                ->with(['type', 'doubleStageSettings.groupStageFormat', 'swissSettings'])
                ->lockForUpdate()
                ->firstOrFail();

            $swissConfig = $this->swissRoundsConfigService->resolve($lockedTournament);
            $configuredTotalRounds = $swissConfig['total_rounds'];

            $groupNumbers = TournamentPlayer::query()
                ->where('tournament_id', $lockedTournament->id)
                ->where('status', 'active')
                ->whereNotNull('group_number')
                ->distinct()
                ->orderBy('group_number')
                ->pluck('group_number')
                ->map(static fn (mixed $value): int => (int) $value)
                ->all();

            if ($groupNumbers === []) {
                throw ValidationException::withMessages([
                    'groups' => ['No double-stage groups exist on this tournament.'],
                ]);
            }

            $nextRoundNumber = (int) TournamentRound::query()
                ->where('tournament_id', $lockedTournament->id)
                ->lockForUpdate()
                ->max('round_number');

            $createdRounds = new EloquentCollection;
            $createdMatches = new EloquentCollection;
            $groupsAdvanced = 0;
            $groupsAtLimit = 0;

            foreach ($groupNumbers as $groupNumber) {
                $groupPlayerIds = TournamentPlayer::query()
                    ->where('tournament_id', $lockedTournament->id)
                    ->where('status', 'active')
                    ->where('group_number', $groupNumber)
                    ->orderByDesc('score')
                    ->orderByDesc('wins')
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id);

                if ($groupPlayerIds->count() < 2) {
                    continue;
                }

                $groupSwissRounds = TournamentRound::query()
                    ->where('tournament_id', $lockedTournament->id)
                    ->where('group_number', $groupNumber)
                    ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
                    ->orderBy('round_number')
                    ->lockForUpdate()
                    ->get();

                if ($groupSwissRounds->isEmpty()) {
                    continue;
                }

                $latestRound = $groupSwissRounds->last();
                if ($this->roundHasIncompleteMatches($latestRound)) {
                    throw ValidationException::withMessages([
                        'group_stage' => ["Group {$groupNumber} still has incomplete matches in its latest round."],
                    ]);
                }

                if ($groupSwissRounds->count() >= $configuredTotalRounds) {
                    $groupsAtLimit++;

                    continue;
                }

                $historicalPairs = $this->resolveGroupHistoricalPairs($lockedTournament, $groupNumber);

                $orderedPlayerIds = $groupPlayerIds->all();
                $byePlayerId = null;

                if (count($orderedPlayerIds) % 2 === 1) {
                    $byePlayerId = $this->resolveByePlayerId($lockedTournament, $groupNumber, collect($orderedPlayerIds));
                    $orderedPlayerIds = array_values(array_filter(
                        $orderedPlayerIds,
                        static fn (int $playerId): bool => $playerId !== $byePlayerId
                    ));
                }

                $pairings = $this->buildNonRematchPairs($orderedPlayerIds, $historicalPairs);
                if ($pairings === null) {
                    throw ValidationException::withMessages([
                        'pairing' => ["Unable to generate non-rematch swiss pairings for group {$groupNumber}."],
                    ]);
                }

                $round = TournamentRound::query()->create([
                    'tournament_id' => $lockedTournament->id,
                    'round_number' => ++$nextRoundNumber,
                    'group_name' => "Group {$groupNumber}",
                    'bracket' => 'upper',
                    'bracket_type' => 'swiss',
                    'group_number' => $groupNumber,
                ]);

                $createdRounds->push($round);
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

                $groupsAdvanced++;
            }

            if ($groupsAdvanced === 0) {
                throw ValidationException::withMessages([
                    'groups' => ['All groups have reached the Swiss round limit.'],
                ]);
            }

            $createdRounds->loadCount('matches');
            $createdMatches->load(['round', 'participant1', 'participant2', 'winnerPlayer']);

            return [
                'rounds' => $createdRounds,
                'matches' => $createdMatches,
                'meta' => [
                    'configured_total_rounds' => $configuredTotalRounds,
                    'groups_advanced' => $groupsAdvanced,
                    'groups_at_limit' => $groupsAtLimit,
                    'rounds_created' => $createdRounds->count(),
                    'matches_created' => $createdMatches->count(),
                ],
            ];
        });
    }

    public function canGenerateAnotherRoundForGroup(Tournament $tournament, int $groupNumber): bool
    {
        $groupPlayerIds = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'active')
            ->where('group_number', $groupNumber)
            ->orderByDesc('score')
            ->orderByDesc('wins')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id);

        if ($groupPlayerIds->count() < 2) {
            return false;
        }

        $historicalPairs = $this->resolveGroupHistoricalPairs($tournament, $groupNumber);
        $orderedPlayerIds = $groupPlayerIds->all();

        if (count($orderedPlayerIds) % 2 === 1) {
            $byePlayerId = $this->resolveByePlayerId($tournament, $groupNumber, collect($orderedPlayerIds));
            $orderedPlayerIds = array_values(array_filter(
                $orderedPlayerIds,
                static fn (int $playerId): bool => $playerId !== $byePlayerId
            ));
        }

        return $this->buildNonRematchPairs($orderedPlayerIds, $historicalPairs) !== null;
    }

    private function roundHasIncompleteMatches(TournamentRound $round): bool
    {
        return TournamentMatch::query()
            ->where('round_id', $round->id)
            ->where('status', '!=', 'completed')
            ->exists();
    }

    /**
     * @return array<string, true>
     */
    private function resolveGroupHistoricalPairs(Tournament $tournament, int $groupNumber): array
    {
        $pairs = [];

        TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->whereHas('round', function (Builder $query) use ($groupNumber): void {
                $query
                    ->where('group_number', $groupNumber)
                    ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss']);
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

    /**
     * @param  Collection<int, int>  $orderedPlayerIds
     */
    private function resolveByePlayerId(Tournament $tournament, int $groupNumber, Collection $orderedPlayerIds): int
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
                ->whereHas('round', function (Builder $query) use ($groupNumber): void {
                    $query
                        ->where('group_number', $groupNumber)
                        ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss']);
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

    private function pairKey(int $a, int $b): string
    {
        return $a < $b ? "{$a}:{$b}" : "{$b}:{$a}";
    }

    private function resolveTournamentTypeKey(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('type')) {
            return $this->normalizeFormatKey($tournament->type?->name);
        }

        $name = $tournament->type()->value('name');

        return $this->normalizeFormatKey(is_string($name) ? $name : null);
    }

    private function resolveDoubleStageGroupStageFormatKey(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('doubleStageSettings') && $tournament->doubleStageSettings) {
            $groupStageFormat = $tournament->doubleStageSettings->relationLoaded('groupStageFormat')
                ? $tournament->doubleStageSettings->groupStageFormat
                : $tournament->doubleStageSettings->groupStageFormat()->first();

            return $this->normalizeFormatKey($groupStageFormat?->name);
        }

        $settings = $tournament->doubleStageSettings()->with('groupStageFormat')->first();

        return $this->normalizeFormatKey($settings?->groupStageFormat?->name);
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
