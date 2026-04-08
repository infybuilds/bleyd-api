<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SwissStandingsService
{
    private const DEFAULT_RANKING_MODE = 'standings_points';

    private const METRIC_GROUP_PRECISION = 10;

    /**
     * @var array<int, string>
     */
    private const DEFAULT_TIE_BREAK_CHAIN = [
        'game_set_wins',
        'game_set_difference',
        'median_buchholz',
    ];

    /**
     * @var array<int, string>
     */
    private const FALLBACK_COMPARISON_CHAIN = [
        'wins_vs_tied_participants',
        'game_set_win_percentage',
        'match_wins',
        'standings_points',
        'game_set_wins',
        'game_set_difference',
        'median_buchholz',
    ];

    /**
     * @return array{
     *     standings: array<int, array<string, mixed>>,
     *     stats: array<int, array<string, mixed>>,
     *     scoring: array<string, float>,
     *     ranking_mode: string,
     *     tie_break_chain: array<int, string>
     * }
     */
    public function buildStandings(Tournament $tournament, ?int $groupNumber = null): array
    {
        $tournament->loadMissing('swissSettings');
        $participants = $this->resolveStandingsParticipants($tournament, $groupNumber);
        $rankingMode = $this->normalizeRankingMode(
            (string) ($tournament->swissSettings?->ranking_mode ?? self::DEFAULT_RANKING_MODE)
        );
        $tieBreakChain = $this->resolveTieBreakChain(
            [
                $tournament->swissSettings?->tie_break_1,
                $tournament->swissSettings?->tie_break_2,
                $tournament->swissSettings?->tie_break_3,
            ]
        );

        $matches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'completed')
            ->whereHas('round', function (Builder $query) use ($groupNumber): void {
                $query->whereRaw("LOWER(REPLACE(REPLACE(COALESCE(bracket_type, ''), '-', '_'), ' ', '_')) = ?", ['swiss']);
                if ($groupNumber !== null) {
                    $query->where('group_number', $groupNumber);
                }
            })
            ->get();

        $data = $this->buildStatsFromMatches($tournament, $participants, $matches);
        $standings = $this->sortStandings($data['stats'], $rankingMode, $tieBreakChain);

        return [
            'standings' => $standings,
            'stats' => $data['stats'],
            'scoring' => $data['scoring'],
            'ranking_mode' => $rankingMode,
            'tie_break_chain' => $tieBreakChain,
        ];
    }

    /**
     * @param  Collection<int, TournamentPlayer>  $participants
     * @param  Collection<int, TournamentMatch>  $matches
     * @return array{
     *     stats: array<int, array<string, mixed>>,
     *     scoring: array<string, float>
     * }
     */
    private function buildStatsFromMatches(Tournament $tournament, Collection $participants, Collection $matches): array
    {
        $tournament->loadMissing('swissSettings');
        $settings = $tournament->swissSettings;

        $pointsMatchWin = $settings ? (float) $settings->points_match_win : 1.0;
        $pointsMatchTie = $settings ? (float) $settings->points_match_tie : 0.5;
        $pointsGameWin = $settings ? (float) $settings->points_game_win : 0.0;
        $pointsGameTie = $settings ? (float) $settings->points_game_tie : 0.0;
        $pointsBye = $settings ? (float) $settings->points_bye : 1.0;

        $scoring = [
            'points_match_win' => $pointsMatchWin,
            'points_match_tie' => $pointsMatchTie,
            'points_game_win' => $pointsGameWin,
            'points_game_tie' => $pointsGameTie,
            'points_bye' => $pointsBye,
        ];

        $stats = [];
        foreach ($participants as $participant) {
            $stats[(int) $participant->id] = [
                'participant_id' => (int) $participant->id,
                'participant' => $participant,
                'seed' => $participant->seed,
                'points' => 0.0,
                'wins' => 0,
                'losses' => 0,
                'draws' => 0,
                'matches_played' => 0,
                'had_bye' => false,
                'opponents' => [],
                'opponent_ids' => [],
                'buchholz' => 0.0,
                'points_scored' => 0,
                'points_conceded' => 0,
                'points_diff' => 0,
                'tb' => 0,
                'head_to_head_wins' => [],
            ];
        }

        foreach ($matches as $match) {
            if (! $match->participant1_id) {
                continue;
            }

            $p1Id = (int) $match->participant1_id;
            $p2Id = $match->participant2_id ? (int) $match->participant2_id : null;
            $p1Score = (int) ($match->participant1_score ?? 0);
            $p2Score = (int) ($match->participant2_score ?? 0);
            $p1Tracked = isset($stats[$p1Id]);
            $p2Tracked = $p2Id !== null && isset($stats[$p2Id]);

            if (! $p1Tracked && ! $p2Tracked) {
                continue;
            }

            if ($match->is_bye || ! $p2Id) {
                if ($p1Tracked) {
                    $stats[$p1Id]['points'] += $pointsBye;
                    $stats[$p1Id]['wins'] += 1;
                    $stats[$p1Id]['matches_played'] += 1;
                    $stats[$p1Id]['had_bye'] = true;
                    $stats[$p1Id]['points_scored'] += $p1Score;
                    $stats[$p1Id]['points_conceded'] += $p2Score;
                }

                continue;
            }

            if ($p1Tracked) {
                $stats[$p1Id]['matches_played'] += 1;
                $stats[$p1Id]['points_scored'] += $p1Score;
                $stats[$p1Id]['points_conceded'] += $p2Score;
                $stats[$p1Id]['points'] += ($p1Score * $pointsGameWin);
            }

            if ($p2Tracked) {
                $stats[$p2Id]['matches_played'] += 1;
                $stats[$p2Id]['points_scored'] += $p2Score;
                $stats[$p2Id]['points_conceded'] += $p1Score;
                $stats[$p2Id]['points'] += ($p2Score * $pointsGameWin);
            }

            if ($p1Tracked && $p2Tracked) {
                $stats[$p1Id]['opponents'][] = $p2Id;
                $stats[$p1Id]['opponent_ids'][$p2Id] = true;
                $stats[$p2Id]['opponents'][] = $p1Id;
                $stats[$p2Id]['opponent_ids'][$p1Id] = true;
            }

            if (! $match->winner_player_id) {
                if ($p1Tracked) {
                    $stats[$p1Id]['points'] += ($pointsMatchTie + $pointsGameTie);
                    $stats[$p1Id]['draws'] += 1;
                }
                if ($p2Tracked) {
                    $stats[$p2Id]['points'] += ($pointsMatchTie + $pointsGameTie);
                    $stats[$p2Id]['draws'] += 1;
                }
            } else {
                $winnerId = (int) $match->winner_player_id;
                $loserId = $winnerId === $p1Id ? $p2Id : $p1Id;

                if (isset($stats[$winnerId])) {
                    $stats[$winnerId]['points'] += $pointsMatchWin;
                    $stats[$winnerId]['wins'] += 1;
                    if ($loserId !== null && isset($stats[$loserId])) {
                        $stats[$winnerId]['head_to_head_wins'][$loserId] = (int) ($stats[$winnerId]['head_to_head_wins'][$loserId] ?? 0) + 1;
                    }
                }

                if (isset($stats[$loserId])) {
                    $stats[$loserId]['losses'] += 1;
                }
            }

        }

        foreach ($stats as $participantId => $record) {
            $opponentPoints = [];
            foreach ($record['opponents'] as $opponentId) {
                $opponentPoints[] = $stats[$opponentId]['points'] ?? 0;
            }

            if (count($opponentPoints) > 2) {
                sort($opponentPoints, SORT_NUMERIC);
                array_shift($opponentPoints);
                array_pop($opponentPoints);
            }

            $stats[$participantId]['buchholz'] = array_sum($opponentPoints);
            $stats[$participantId]['points_diff'] =
                (int) $record['points_scored'] - (int) $record['points_conceded'];
        }

        return [
            'stats' => $stats,
            'scoring' => $scoring,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $stats
     * @param  array<int, string>  $tieBreakChain
     * @return array<int, array<string, mixed>>
     */
    private function sortStandings(array $stats, string $rankingMode, array $tieBreakChain): array
    {
        $entries = array_values($stats);
        $configuredChain = $this->uniqueRuleChain(array_merge([$rankingMode], $tieBreakChain));
        $comparisonRules = $configuredChain;

        foreach (self::FALLBACK_COMPARISON_CHAIN as $rule) {
            if (in_array($rule, $comparisonRules, true)) {
                continue;
            }

            $comparisonRules[] = $rule;
        }

        return $this->sortEntryGroup($entries, $comparisonRules, 0);
    }

    private function seedSortValue(?int $seed): int
    {
        return $seed ?? PHP_INT_MAX;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<int, string>  $comparisonRules
     * @return array<int, array<string, mixed>>
     */
    private function sortEntryGroup(array $entries, array $comparisonRules, int $ruleIndex): array
    {
        if (count($entries) <= 1) {
            return $entries;
        }

        if (! isset($comparisonRules[$ruleIndex])) {
            return $this->sortBySeedAndParticipant($entries);
        }

        $rule = $comparisonRules[$ruleIndex];
        $groupParticipantIds = array_values(array_map(
            static fn (array $entry): int => (int) $entry['participant_id'],
            $entries
        ));

        foreach ($entries as $index => $entry) {
            if ($rule !== 'wins_vs_tied_participants') {
                continue;
            }

            $entries[$index]['tb'] = (int) $this->metricValueForGroup($entry, $rule, $groupParticipantIds);
        }

        usort(
            $entries,
            fn (array $a, array $b): int => $this->compareMetricForGroup($a, $b, $rule, $groupParticipantIds)
        );

        $groupedEntries = [];
        $groupOrder = [];

        foreach ($entries as $entry) {
            $metricKey = $this->metricGroupingKey(
                $this->metricValueForGroup($entry, $rule, $groupParticipantIds)
            );

            if (! array_key_exists($metricKey, $groupedEntries)) {
                $groupedEntries[$metricKey] = [];
                $groupOrder[] = $metricKey;
            }

            $groupedEntries[$metricKey][] = $entry;
        }

        $resolved = [];

        foreach ($groupOrder as $metricKey) {
            $group = $groupedEntries[$metricKey];

            if (count($group) === 1) {
                $resolved[] = $group[0];

                continue;
            }

            array_push($resolved, ...$this->sortEntryGroup($group, $comparisonRules, $ruleIndex + 1));
        }

        return $resolved;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array<string, mixed>>
     */
    private function sortBySeedAndParticipant(array $entries): array
    {
        usort(
            $entries,
            function (array $a, array $b): int {
                $seedComparison = $this->seedSortValue(isset($a['seed']) ? (int) $a['seed'] : null)
                    <=> $this->seedSortValue(isset($b['seed']) ? (int) $b['seed'] : null);

                if ($seedComparison !== 0) {
                    return $seedComparison;
                }

                return (int) $a['participant_id'] <=> (int) $b['participant_id'];
            }
        );

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @param  array<int, int>  $groupParticipantIds
     */
    private function compareMetricForGroup(array $a, array $b, string $rule, array $groupParticipantIds): int
    {
        $left = $this->metricValueForGroup($a, $rule, $groupParticipantIds);
        $right = $this->metricValueForGroup($b, $rule, $groupParticipantIds);

        return $right <=> $left;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<int, int>  $groupParticipantIds
     */
    private function metricValueForGroup(array $entry, string $rule, array $groupParticipantIds): float
    {
        if ($rule === 'wins_vs_tied_participants') {
            return (float) $this->winsVsTiedParticipantsValue($entry, $groupParticipantIds);
        }

        return $this->metricValue($entry, $rule);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<int, int>  $groupParticipantIds
     */
    private function winsVsTiedParticipantsValue(array $entry, array $groupParticipantIds): int
    {
        $participantId = (int) ($entry['participant_id'] ?? 0);
        $headToHeadWins = isset($entry['head_to_head_wins']) && is_array($entry['head_to_head_wins'])
            ? $entry['head_to_head_wins']
            : [];
        $total = 0;

        foreach ($groupParticipantIds as $opponentId) {
            if ($opponentId === $participantId) {
                continue;
            }

            $total += (int) ($headToHeadWins[$opponentId] ?? 0);
        }

        return $total;
    }

    /**
     * @param  array<int, string>  $rules
     * @return array<int, string>
     */
    private function uniqueRuleChain(array $rules): array
    {
        $resolved = [];

        foreach ($rules as $rule) {
            if (! is_string($rule) || in_array($rule, $resolved, true)) {
                continue;
            }

            $resolved[] = $rule;
        }

        return $resolved;
    }

    private function metricGroupingKey(float $value): string
    {
        return number_format($value, self::METRIC_GROUP_PRECISION, '.', '');
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function metricValue(array $entry, string $rule): float
    {
        return match ($rule) {
            'match_wins' => (float) ((int) ($entry['wins'] ?? 0)),
            'standings_points' => (float) ($entry['points'] ?? 0.0),
            'game_set_wins' => (float) ((int) ($entry['points_scored'] ?? 0)),
            'game_set_win_percentage' => $this->gameSetWinPercentage($entry),
            'game_set_difference' => (float) ((int) ($entry['points_diff'] ?? 0)),
            'wins_vs_tied_participants' => (float) $this->winsVsTiedParticipantsValue($entry, []),
            'median_buchholz' => (float) ($entry['buchholz'] ?? 0.0),
            default => 0.0,
        };
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function gameSetWinPercentage(array $entry): float
    {
        $won = (int) ($entry['points_scored'] ?? 0);
        $lost = (int) ($entry['points_conceded'] ?? 0);
        $total = $won + $lost;

        if ($total <= 0) {
            return 0.0;
        }

        return $won / $total;
    }

    /**
     * @param  array<int, mixed>  $submittedTieBreaks
     * @return array<int, string>
     */
    private function resolveTieBreakChain(array $submittedTieBreaks): array
    {
        $resolved = [];

        foreach ($submittedTieBreaks as $value) {
            $normalized = $this->normalizeTieBreakRule(is_string($value) ? $value : '');
            if ($normalized === null) {
                continue;
            }

            if (in_array($normalized, $resolved, true)) {
                continue;
            }

            $resolved[] = $normalized;
        }

        foreach (self::DEFAULT_TIE_BREAK_CHAIN as $rule) {
            if (in_array($rule, $resolved, true)) {
                continue;
            }

            $resolved[] = $rule;
        }

        return array_slice($resolved, 0, 3);
    }

    private function normalizeRankingMode(string $value): string
    {
        return $this->normalizeTieBreakRule($value) ?? self::DEFAULT_RANKING_MODE;
    }

    private function normalizeTieBreakRule(string $value): ?string
    {
        $normalized = strtolower(trim($value));
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized);

        $allowed = [
            'match_wins',
            'standings_points',
            'game_set_wins',
            'game_set_win_percentage',
            'game_set_difference',
            'wins_vs_tied_participants',
            'median_buchholz',
        ];

        if (! is_string($normalized) || ! in_array($normalized, $allowed, true)) {
            return null;
        }

        return $normalized;
    }

    /**
     * @return Collection<int, TournamentPlayer>
     */
    private function resolveStandingsParticipants(Tournament $tournament, ?int $groupNumber = null): Collection
    {
        $tournament->loadMissing('registration');

        $eligibleQuery = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'active')
            ->where('column_num', 1);

        if ($groupNumber !== null) {
            $eligibleQuery->where('group_number', $groupNumber);
        }

        if ($tournament->registration?->require_check_in) {
            $eligibleQuery->whereNotNull('checked_in_at');
        }

        $eligibleIds = $eligibleQuery->pluck('id')->all();

        $inactiveIds = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('column_num', 1)
            ->where('status', 'inactive')
            ->when($groupNumber !== null, function ($query) use ($groupNumber): void {
                $query->where('group_number', $groupNumber);
            })
            ->pluck('id')
            ->all();

        $participantIds = array_values(array_unique(array_merge($eligibleIds, $inactiveIds)));

        if ($participantIds === []) {
            return collect();
        }

        /** @var Collection<int, TournamentPlayer> $participants */
        $participants = TournamentPlayer::query()
            ->whereIn('id', $participantIds)
            ->with('playerProfile')
            ->orderByRaw('seed is null')
            ->orderBy('seed')
            ->orderBy('id')
            ->get();

        return $participants;
    }
}
