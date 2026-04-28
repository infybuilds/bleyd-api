<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use App\Models\TournamentSwissSetting;

class SwissRoundsConfigService
{
    /**
     * @return array{
     *     total_rounds: int,
     *     initial_total_rounds: int,
     *     minimum_total_rounds: int,
     *     maximum_total_rounds: int,
     *     locked_minimum_total_rounds: int
     * }
     */
    public function resolve(Tournament $tournament, ?TournamentSwissSetting $settings = null): array
    {
        $resolvedSettings = $settings;

        if (! $resolvedSettings) {
            if ($tournament->relationLoaded('swissSettings')) {
                $loadedSettings = $tournament->swissSettings;
                $resolvedSettings = $loadedSettings instanceof TournamentSwissSetting ? $loadedSettings : null;
            } else {
                $resolvedSettings = $tournament->swissSettings()->first();
            }
        }

        $isDoubleStageSwiss = $this->isDoubleStageSwissTournament($tournament);
        $minimumTotalRounds = $this->resolveMinimumTotalRounds($tournament, $isDoubleStageSwiss);
        $initialTotalRounds = $isDoubleStageSwiss
            ? $minimumTotalRounds
            : (
                $this->sanitizePositiveInt($resolvedSettings?->initial_total_rounds)
                ?? $this->sanitizePositiveInt($resolvedSettings?->total_rounds)
                ?? $minimumTotalRounds
            );
        $maximumTotalRounds = $this->resolveMaximumTotalRounds(
            tournament: $tournament,
            initialTotalRounds: $initialTotalRounds,
            isDoubleStageSwiss: $isDoubleStageSwiss,
        );

        $totalRounds = $this->sanitizePositiveInt($resolvedSettings?->total_rounds) ?? $initialTotalRounds;
        if ($isDoubleStageSwiss) {
            $totalRounds = max($minimumTotalRounds, min($totalRounds, $maximumTotalRounds));
        }

        $highestScoredRound = $this->resolveHighestScoredRoundNumber($tournament, $isDoubleStageSwiss);

        // Must always be strictly above the highest round that has a score entered,
        // and never below the initial baseline.
        $lockedMinimumTotalRounds = max($initialTotalRounds, $highestScoredRound + 1);

        return [
            'total_rounds' => $totalRounds,
            'initial_total_rounds' => $initialTotalRounds,
            'minimum_total_rounds' => $minimumTotalRounds,
            'maximum_total_rounds' => $maximumTotalRounds,
            'locked_minimum_total_rounds' => $lockedMinimumTotalRounds,
        ];
    }

    private function resolveHighestScoredRoundNumber(Tournament $tournament, bool $isDoubleStageSwiss): int
    {
        if ($isDoubleStageSwiss) {
            return (int) (TournamentRound::query()
                ->where('tournament_id', $tournament->id)
                ->whereNotNull('group_number')
                ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
                ->whereHas('matches', function ($query): void {
                    $query->where(function ($inner): void {
                        $inner->whereNotNull('participant1_score')
                            ->orWhereNotNull('participant2_score');
                    });
                })
                ->selectRaw('COUNT(*) as scored_rounds')
                ->groupBy('group_number')
                ->pluck('scored_rounds')
                ->max() ?? 0);
        }

        return (int) TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
            ->whereHas('matches', function ($query): void {
                $query->where(function ($inner): void {
                    $inner->whereNotNull('participant1_score')
                        ->orWhereNotNull('participant2_score');
                });
            })
            ->max('round_number') ?? 0;
    }

    private function resolveMinimumTotalRounds(Tournament $tournament, bool $isDoubleStageSwiss): int
    {
        if ($isDoubleStageSwiss) {
            $groupPlayerCounts = $this->resolveDoubleStageSwissGroupPlayerCounts($tournament);
            if ($groupPlayerCounts !== []) {
                return max(array_map(
                    fn (int $count): int => $this->minimumRoundsForPlayerCount($count),
                    $groupPlayerCounts
                ));
            }
        }

        return $this->minimumRoundsForPlayerCount($this->resolveReferencePlayerCount($tournament));
    }

    private function resolveMaximumTotalRounds(
        Tournament $tournament,
        int $initialTotalRounds,
        bool $isDoubleStageSwiss,
    ): int {
        if ($isDoubleStageSwiss) {
            $groupPlayerCounts = $this->resolveDoubleStageSwissGroupPlayerCounts($tournament);
            if ($groupPlayerCounts !== []) {
                return min(array_map(
                    fn (int $count): int => $this->minimumRoundsForPlayerCount($count) + 5,
                    $groupPlayerCounts
                ));
            }
        }

        return $initialTotalRounds + 5;
    }

    /**
     * @return array<int, int>
     */
    private function resolveDoubleStageSwissGroupPlayerCounts(Tournament $tournament): array
    {
        $actualGroupCounts = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'active')
            ->whereNotNull('group_number')
            ->selectRaw('group_number, COUNT(*) as player_count')
            ->groupBy('group_number')
            ->orderBy('group_number')
            ->pluck('player_count')
            ->map(static fn (mixed $count): int => (int) $count)
            ->filter(static fn (int $count): bool => $count >= 2)
            ->values()
            ->all();

        if ($actualGroupCounts !== []) {
            return $actualGroupCounts;
        }

        $groupSize = $this->resolveDoubleStageGroupSize($tournament);
        if ($groupSize === null) {
            return [];
        }

        return $this->projectDoubleStageGroupCounts(
            playerCount: $this->resolveReferencePlayerCount($tournament),
            groupSize: $groupSize,
        );
    }

    /**
     * Mirror StartTournamentService::buildDoubleStageGroups so Swiss round
     * limits match the actual group distribution that will be generated.
     *
     * @return array<int, int>
     */
    private function projectDoubleStageGroupCounts(int $playerCount, int $groupSize): array
    {
        if ($playerCount < 2 || $groupSize < 2) {
            return [];
        }

        $maxGroupCountWithoutSingletons = max(1, intdiv($playerCount, 2));
        $preferredGroupCount = (int) ceil($playerCount / $groupSize);
        $groupCount = max(1, min($preferredGroupCount, $maxGroupCountWithoutSingletons));
        $groups = array_fill(1, $groupCount, 0);
        $groupIndex = 0;
        $direction = 1;

        for ($player = 0; $player < $playerCount; $player++) {
            $groupNumber = $groupIndex + 1;
            $groups[$groupNumber]++;

            if ($groupCount === 1) {
                continue;
            }

            if ($direction === 1) {
                if ($groupIndex === $groupCount - 1) {
                    $direction = -1;
                } else {
                    $groupIndex++;
                }

                continue;
            }

            if ($groupIndex === 0) {
                $direction = 1;
            } else {
                $groupIndex--;
            }
        }

        return array_values(array_filter($groups, static fn (int $count): bool => $count >= 2));
    }

    private function resolveReferencePlayerCount(Tournament $tournament): int
    {
        $activePlayers = 0;
        if ($tournament->relationLoaded('players')) {
            $activePlayers = $tournament->players
                ->where('status', 'active')
                ->count();
        } else {
            $activePlayers = (int) $tournament->players()
                ->where('status', 'active')
                ->count();
        }

        $registeredPlayers = (int) ($tournament->players_count ?? 0);
        if ($registeredPlayers < 2 && $tournament->relationLoaded('players')) {
            $registeredPlayers = max(0, $tournament->players->count());
        } elseif ($registeredPlayers < 2) {
            $registeredPlayers = (int) $tournament->players()->count();
        }

        return max(
            2,
            $activePlayers,
            $registeredPlayers,
            (int) ($tournament->max_players ?? 0),
        );
    }

    private function minimumRoundsForPlayerCount(int $playerCount): int
    {
        return max(1, (int) ceil(log(max(2, $playerCount), 2)));
    }

    private function resolveDoubleStageGroupSize(Tournament $tournament): ?int
    {
        $groupSize = null;

        if ($tournament->relationLoaded('doubleStageSettings') && $tournament->doubleStageSettings) {
            $groupSize = $tournament->doubleStageSettings->group_size;
        } else {
            $groupSize = $tournament->doubleStageSettings()->value('group_size');
        }

        return $this->sanitizePositiveInt($groupSize);
    }

    private function isDoubleStageSwissTournament(Tournament $tournament): bool
    {
        $typeName = null;
        if ($tournament->relationLoaded('type')) {
            $typeName = $tournament->type?->name;
        } else {
            $typeName = $tournament->type()->value('name');
        }

        if ($this->normalizeKey($typeName) !== 'double_stage') {
            return false;
        }

        $groupStageFormatName = null;
        if ($tournament->relationLoaded('doubleStageSettings') && $tournament->doubleStageSettings) {
            $settings = $tournament->doubleStageSettings;
            $groupStageFormat = $settings->relationLoaded('groupStageFormat')
                ? $settings->groupStageFormat
                : $settings->groupStageFormat()->first();
            $groupStageFormatName = $groupStageFormat?->name;
        } else {
            $groupStageFormatName = $tournament->doubleStageSettings()
                ->with('groupStageFormat')
                ->first()?->groupStageFormat?->name;
        }

        return $this->normalizeKey($groupStageFormatName) === 'swiss';
    }

    private function normalizeKey(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $normalized = strtolower(trim($value));
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized);

        return $normalized ?: null;
    }

    private function sanitizePositiveInt(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $resolved = (int) $value;

        return $resolved > 0 ? $resolved : null;
    }
}
