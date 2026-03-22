<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class RoundRobinStandingsService
{
    /**
     * @return array{
     *     standings: array<int, array<string, mixed>>,
     *     stats: array<int, array<string, mixed>>,
     *     scoring: array<string, float>,
     *     ranking_mode: string
     * }
     */
    public function buildStandings(Tournament $tournament): array
    {
        $tournament->loadMissing('roundRobinSettings');

        $roundsPerOpponent = $this->normalizeRoundsPerOpponent(
            (int) ($tournament->roundRobinSettings?->rounds_per_opponent ?? 1)
        );
        $rankingMode = $this->normalizeRankingMode((string) ($tournament->roundRobinSettings?->ranking_mode ?? 'match_wins'));
        $scoring = $this->resolveScoringSettingsFromTournament($tournament);

        $participants = $this->resolveStandingsParticipants($tournament);

        $matches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'completed')
            ->whereHas('round', function (Builder $query): void {
                $query->whereRaw("LOWER(REPLACE(REPLACE(COALESCE(bracket_type, ''), '-', '_'), ' ', '_')) = ?", ['round_robin']);
            })
            ->get();

        $data = $this->buildStatsFromMatches($participants, $matches, $roundsPerOpponent, $scoring);
        $standings = $this->sortStandings($data['stats'], $rankingMode);

        return [
            'standings' => $standings,
            'stats' => $data['stats'],
            'scoring' => $data['scoring'],
            'ranking_mode' => $rankingMode,
        ];
    }

    /**
     * @return array<string, float>
     */
    private function resolveScoringSettingsFromTournament(Tournament $tournament): array
    {
        $settings = $tournament->roundRobinSettings;

        return [
            'points_match_win' => $this->normalizePointsValue($settings?->points_match_win, 1.0),
            'points_match_tie' => $this->normalizePointsValue($settings?->points_match_tie, 0.5),
            'points_game_win' => $this->normalizePointsValue($settings?->points_game_win, 0.0),
            'points_game_tie' => $this->normalizePointsValue($settings?->points_game_tie, 0.0),
            'points_bye' => $this->normalizePointsValue($settings?->points_bye, 1.0),
        ];
    }

    /**
     * @param  Collection<int, TournamentPlayer>  $participants
     * @param  Collection<int, TournamentMatch>  $matches
     * @param  array<string, float>  $scoring
     * @return array{
     *     stats: array<int, array<string, mixed>>,
     *     scoring: array<string, float>
     * }
     */
    private function buildStatsFromMatches(
        Collection $participants,
        Collection $matches,
        int $roundsPerOpponent,
        array $scoring
    ): array {
        $pointsMatchWin = (float) ($scoring['points_match_win'] ?? 1.0);
        $pointsMatchTie = (float) ($scoring['points_match_tie'] ?? 0.5);
        $pointsGameWin = (float) ($scoring['points_game_win'] ?? 0.0);
        $pointsGameTie = (float) ($scoring['points_game_tie'] ?? 0.0);
        $pointsBye = (float) ($scoring['points_bye'] ?? 1.0);

        $participantCount = $participants->count();
        $baseRounds = $participantCount > 1
            ? ($participantCount % 2 === 0 ? ($participantCount - 1) : $participantCount)
            : 0;
        $totalScheduledPerParticipant = $baseRounds * $roundsPerOpponent;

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
                'tb' => 0,
                'set_wins' => 0,
                'set_ties' => 0,
                'points_scored' => 0,
                'points_conceded' => 0,
                'points_diff' => 0,
                'played' => 0,
                'remaining' => $totalScheduledPerParticipant,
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
                    $stats[$p1Id]['set_wins'] += $p1Score;
                }

                continue;
            }

            if ($p1Tracked) {
                $stats[$p1Id]['matches_played'] += 1;
                $stats[$p1Id]['points_scored'] += $p1Score;
                $stats[$p1Id]['points_conceded'] += $p2Score;
                $stats[$p1Id]['set_wins'] += $p1Score;
                $stats[$p1Id]['points'] += ($p1Score * $pointsGameWin);
            }

            if ($p2Tracked) {
                $stats[$p2Id]['matches_played'] += 1;
                $stats[$p2Id]['points_scored'] += $p2Score;
                $stats[$p2Id]['points_conceded'] += $p1Score;
                $stats[$p2Id]['set_wins'] += $p2Score;
                $stats[$p2Id]['points'] += ($p2Score * $pointsGameWin);
            }

            if (! $match->winner_player_id) {
                if ($p1Tracked) {
                    $stats[$p1Id]['points'] += ($pointsMatchTie + $pointsGameTie);
                    $stats[$p1Id]['draws'] += 1;
                    $stats[$p1Id]['set_ties'] += 1;
                }
                if ($p2Tracked) {
                    $stats[$p2Id]['points'] += ($pointsMatchTie + $pointsGameTie);
                    $stats[$p2Id]['draws'] += 1;
                    $stats[$p2Id]['set_ties'] += 1;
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
        }

        foreach ($stats as $participantId => $record) {
            $stats[$participantId]['points_diff'] = (int) $record['points_scored'] - (int) $record['points_conceded'];
            $stats[$participantId]['played'] = (int) $record['matches_played'];
            $stats[$participantId]['remaining'] = max($totalScheduledPerParticipant - (int) $record['matches_played'], 0);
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
            'scoring' => $scoring,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $stats
     * @return array<int, array<string, mixed>>
     */
    private function sortStandings(array $stats, string $rankingMode): array
    {
        $entries = array_values($stats);

        usort($entries, fn (array $a, array $b): int => $this->compareEntries($a, $b, $rankingMode));

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function compareEntries(array $a, array $b, string $rankingMode): int
    {
        if ($rankingMode === 'points') {
            $rankingMode = 'points_scored';
        }

        if ($rankingMode === 'standings_points') {
            if ((float) $a['points'] !== (float) $b['points']) {
                return (float) $b['points'] <=> (float) $a['points'];
            }

            if ((int) $a['tb'] !== (int) $b['tb']) {
                return (int) $b['tb'] <=> (int) $a['tb'];
            }

            if ((int) $a['set_wins'] !== (int) $b['set_wins']) {
                return (int) $b['set_wins'] <=> (int) $a['set_wins'];
            }

            if ((int) $a['set_ties'] !== (int) $b['set_ties']) {
                return (int) $b['set_ties'] <=> (int) $a['set_ties'];
            }

            if ((int) $a['points_diff'] !== (int) $b['points_diff']) {
                return (int) $b['points_diff'] <=> (int) $a['points_diff'];
            }

            return $this->seedSortValue(isset($a['seed']) ? (int) $a['seed'] : null)
                <=> $this->seedSortValue(isset($b['seed']) ? (int) $b['seed'] : null);
        }

        if ($rankingMode === 'points_scored' || $rankingMode === 'game_wins') {
            if ((int) $a['set_wins'] !== (int) $b['set_wins']) {
                return (int) $b['set_wins'] <=> (int) $a['set_wins'];
            }

            if ((int) $a['wins'] !== (int) $b['wins']) {
                return (int) $b['wins'] <=> (int) $a['wins'];
            }
        } elseif ((int) $a['wins'] !== (int) $b['wins']) {
            return (int) $b['wins'] <=> (int) $a['wins'];
        }

        if ((int) $a['tb'] !== (int) $b['tb']) {
            return (int) $b['tb'] <=> (int) $a['tb'];
        }

        if ((int) $a['set_wins'] !== (int) $b['set_wins']) {
            return (int) $b['set_wins'] <=> (int) $a['set_wins'];
        }

        if ((int) $a['set_ties'] !== (int) $b['set_ties']) {
            return (int) $b['set_ties'] <=> (int) $a['set_ties'];
        }

        if ((float) $a['points'] !== (float) $b['points']) {
            return (float) $b['points'] <=> (float) $a['points'];
        }

        if ((int) $a['points_diff'] !== (int) $b['points_diff']) {
            return (int) $b['points_diff'] <=> (int) $a['points_diff'];
        }

        return $this->seedSortValue(isset($a['seed']) ? (int) $a['seed'] : null)
            <=> $this->seedSortValue(isset($b['seed']) ? (int) $b['seed'] : null);
    }

    private function normalizeRoundsPerOpponent(int $value): int
    {
        if ($value < 1) {
            return 1;
        }

        if ($value > 3) {
            return 3;
        }

        return $value;
    }

    private function normalizeRankingMode(string $rankingMode): string
    {
        $normalized = trim($rankingMode);
        $allowed = ['match_wins', 'points_scored', 'game_wins', 'standings_points', 'points'];

        if (! in_array($normalized, $allowed, true)) {
            return 'match_wins';
        }

        return $normalized;
    }

    private function normalizePointsValue(mixed $value, float $default): float
    {
        if ($value === null || $value === '') {
            return $default;
        }

        return (float) $value;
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
