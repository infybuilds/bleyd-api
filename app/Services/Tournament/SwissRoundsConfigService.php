<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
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
        $minimumTotalRounds = $this->resolveMinimumTotalRounds($tournament);
        $initialTotalRounds = $this->sanitizePositiveInt($resolvedSettings?->initial_total_rounds)
            ?? $this->sanitizePositiveInt($resolvedSettings?->total_rounds)
            ?? $minimumTotalRounds;
        $maximumTotalRounds = $initialTotalRounds + 5;

        $totalRounds = $this->sanitizePositiveInt($resolvedSettings?->total_rounds) ?? $initialTotalRounds;
        if ($isDoubleStageSwiss) {
            $totalRounds = max($minimumTotalRounds, min($totalRounds, $maximumTotalRounds));
        }

        $highestScoredRound = $this->resolveHighestScoredRoundNumber($tournament, $isDoubleStageSwiss);

        // Cannot drop the total below the highest round that already has a score,
        // and never below the initial baseline. Equality is allowed so an organizer
        // who extended past their needs can revert to the last scored round.
        $lockedMinimumTotalRounds = max($initialTotalRounds, $highestScoredRound);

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

    private function resolveMinimumTotalRounds(Tournament $tournament): int
    {
        return $this->minimumRoundsForPlayerCount($this->resolveReferencePlayerCount($tournament));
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
