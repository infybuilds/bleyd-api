<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SwissStandingsService
{
    /**
     * @return array{
     *     standings: array<int, array<string, mixed>>,
     *     stats: array<int, array<string, mixed>>,
     *     scoring: array<string, float>
     * }
     */
    public function buildStandings(Tournament $tournament): array
    {
        $participants = $this->resolveStandingsParticipants($tournament);

        $matches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'completed')
            ->whereHas('round', function (Builder $query): void {
                $query->whereRaw("LOWER(REPLACE(REPLACE(COALESCE(bracket_type, ''), '-', '_'), ' ', '_')) = ?", ['swiss']);
            })
            ->get();

        $data = $this->buildStatsFromMatches($tournament, $participants, $matches);
        $standings = $this->sortStandings($data['stats'], $data['head_to_head']);

        return [
            'standings' => $standings,
            'stats' => $data['stats'],
            'scoring' => $data['scoring'],
        ];
    }

    /**
     * @param  Collection<int, TournamentPlayer>  $participants
     * @param  Collection<int, TournamentMatch>  $matches
     * @return array{
     *     stats: array<int, array<string, mixed>>,
     *     head_to_head: array<string, int|null>,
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
            ];
        }

        $headToHead = [];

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
                }

                if (isset($stats[$loserId])) {
                    $stats[$loserId]['losses'] += 1;
                }
            }

            $pairKey = $this->pairKey($p1Id, $p2Id);
            if (! isset($headToHead[$pairKey])) {
                $headToHead[$pairKey] = $match->winner_player_id ? (int) $match->winner_player_id : null;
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

        foreach ($matches as $match) {
            if ($match->is_bye || ! $match->participant1_id || ! $match->participant2_id || ! $match->winner_player_id) {
                continue;
            }

            $winnerId = (int) $match->winner_player_id;
            $loserId = $winnerId === (int) $match->participant1_id
                ? (int) $match->participant2_id
                : (int) $match->participant1_id;

            if (! isset($stats[$winnerId], $stats[$loserId])) {
                continue;
            }

            if ($this->pointsKey((float) $stats[$winnerId]['points'])
                === $this->pointsKey((float) $stats[$loserId]['points'])) {
                $stats[$winnerId]['tb'] += 1;
            }
        }

        return [
            'stats' => $stats,
            'head_to_head' => $headToHead,
            'scoring' => $scoring,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $stats
     * @param  array<string, int|null>  $headToHead
     * @return array<int, array<string, mixed>>
     */
    private function sortStandings(array $stats, array $headToHead): array
    {
        $groups = [];
        foreach ($stats as $record) {
            $key = $this->pointsKey((float) $record['points']);
            $groups[$key][] = $record;
        }

        uksort($groups, static fn (string $a, string $b): int => (float) $b <=> (float) $a);

        $standings = [];

        foreach ($groups as $group) {
            usort($group, function (array $a, array $b): int {
                if ((float) $a['buchholz'] !== (float) $b['buchholz']) {
                    return (float) $b['buchholz'] <=> (float) $a['buchholz'];
                }

                return $this->seedSortValue(isset($a['seed']) ? (int) $a['seed'] : null)
                    <=> $this->seedSortValue(isset($b['seed']) ? (int) $b['seed'] : null);
            });

            if (count($group) === 2 && (float) $group[0]['buchholz'] === (float) $group[1]['buchholz']) {
                $aId = (int) $group[0]['participant_id'];
                $bId = (int) $group[1]['participant_id'];
                $winner = $this->headToHeadWinner($headToHead, $aId, $bId);

                if ($winner === $bId) {
                    $group = [$group[1], $group[0]];
                }
            }

            $standings = array_merge($standings, $group);
        }

        return $standings;
    }

    /**
     * @param  array<string, int|null>  $headToHead
     */
    private function headToHeadWinner(array $headToHead, int $aId, int $bId): ?int
    {
        return $headToHead[$this->pairKey($aId, $bId)] ?? null;
    }

    private function pairKey(int $aId, int $bId): string
    {
        $min = min($aId, $bId);
        $max = max($aId, $bId);

        return $min.'-'.$max;
    }

    private function pointsKey(float $points): string
    {
        return number_format($points, 2, '.', '');
    }

    private function seedSortValue(?int $seed): int
    {
        return $seed ?? PHP_INT_MAX;
    }

    /**
     * @return Collection<int, TournamentPlayer>
     */
    private function resolveStandingsParticipants(Tournament $tournament): Collection
    {
        $tournament->loadMissing('registration');

        $eligibleQuery = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'active')
            ->where('column_num', 1);

        if ($tournament->registration?->require_check_in) {
            $eligibleQuery->whereNotNull('checked_in_at');
        }

        $eligibleIds = $eligibleQuery->pluck('id')->all();

        $inactiveIds = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('column_num', 1)
            ->where('status', 'inactive')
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
