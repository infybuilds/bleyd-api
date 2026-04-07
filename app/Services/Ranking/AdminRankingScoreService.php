<?php

namespace App\Services\Ranking;

use App\Models\RankingScore;

class AdminRankingScoreService
{
    public function updatePoints(RankingScore $score, float $points): RankingScore
    {
        $score->update(['points' => $points]);
        $this->recalculateBoardRanks($score->leaderboard_id);
        $score->refresh()->load(['playerProfile.city', 'playerProfile.province', 'playerProfile.owner']);

        return $score;
    }

    public function deleteScore(RankingScore $score): void
    {
        $leaderboardId = $score->leaderboard_id;
        $score->delete();
        $this->recalculateBoardRanks($leaderboardId);
    }

    private function recalculateBoardRanks(int $leaderboardId): void
    {
        $scoreIds = RankingScore::query()
            ->join('users', 'users.id', '=', 'ranking_scores.user_id')
            ->where('leaderboard_id', $leaderboardId)
            ->orderByDesc('points')
            ->orderByDesc('wins')
            ->orderBy('losses')
            ->orderByDesc('last_activity_at')
            ->orderBy('users.id')
            ->pluck('ranking_scores.id')
            ->all();

        foreach ($scoreIds as $index => $scoreId) {
            RankingScore::query()
                ->where('id', (int) $scoreId)
                ->update(['rank_position' => $index + 1]);
        }
    }
}
