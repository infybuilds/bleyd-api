<?php

namespace App\Services\Ranking;

use App\Models\RankingScore;

class AdminRankingScoreService
{
    public function updatePoints(RankingScore $score, float $points): RankingScore
    {
        $score->update(['points' => $points]);
        $this->recalculateBoardRanks($score->leaderboard_id);
        $score->refresh()->load('user');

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
            ->where('leaderboard_id', $leaderboardId)
            ->orderByDesc('points')
            ->orderByDesc('wins')
            ->orderBy('losses')
            ->orderByDesc('last_activity_at')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        foreach ($scoreIds as $index => $scoreId) {
            RankingScore::query()
                ->where('id', (int) $scoreId)
                ->update(['rank_position' => $index + 1]);
        }
    }
}
