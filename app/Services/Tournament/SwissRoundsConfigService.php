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

        $minimumTotalRounds = $this->resolveMinimumTotalRounds($tournament);
        $initialTotalRounds = $this->sanitizePositiveInt($resolvedSettings?->initial_total_rounds)
            ?? $this->sanitizePositiveInt($resolvedSettings?->total_rounds)
            ?? $minimumTotalRounds;
        $totalRounds = $this->sanitizePositiveInt($resolvedSettings?->total_rounds) ?? $initialTotalRounds;
        $highestScoredRound = $this->resolveHighestScoredRoundNumber($tournament);

        // Must always be strictly above the highest round that has a score entered,
        // and never below the initial baseline.
        $lockedMinimumTotalRounds = max($initialTotalRounds, $highestScoredRound + 1);

        return [
            'total_rounds' => $totalRounds,
            'initial_total_rounds' => $initialTotalRounds,
            'minimum_total_rounds' => $minimumTotalRounds,
            'maximum_total_rounds' => $initialTotalRounds + 5,
            'locked_minimum_total_rounds' => $lockedMinimumTotalRounds,
        ];
    }

    private function resolveHighestScoredRoundNumber(Tournament $tournament): int
    {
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

        $referencePlayerCount = max(
            2,
            $activePlayers,
            $registeredPlayers,
            (int) ($tournament->max_players ?? 0),
        );

        return max(1, (int) ceil(log($referencePlayerCount, 2)));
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
