<?php

namespace App\Services\Ranking;

use App\Models\RankingBoard;
use App\Models\RankingScore;
use Illuminate\Pagination\CursorPaginator;

class ListRankingBoardScoresService
{
    private const MAX_BOARD_SCORES = 100;

    /**
     * @param  array<string, mixed>  $filters
     */
    public function handle(RankingBoard $board, array $filters): CursorPaginator
    {
        $sortBy = $filters['sort_by'] ?? 'rank_position';
        $sortDir = $filters['sort_dir'] ?? ($sortBy === 'points' ? 'desc' : 'asc');
        $perPage = max(1, min((int) ($filters['per_page'] ?? 20), self::MAX_BOARD_SCORES));

        $topScoreIds = RankingScore::query()
            ->where('leaderboard_id', $board->id)
            ->orderBy($sortBy, $sortDir)
            ->orderBy('id', $sortDir)
            ->limit(self::MAX_BOARD_SCORES)
            ->pluck('id');

        return RankingScore::query()
            ->where('leaderboard_id', $board->id)
            ->when(
                $topScoreIds->isNotEmpty(),
                fn ($query) => $query->whereIn('id', $topScoreIds->all()),
                fn ($query) => $query->whereRaw('1 = 0')
            )
            ->with('user')
            ->orderBy($sortBy, $sortDir)
            ->orderBy('id', $sortDir)
            ->cursorPaginate($perPage);
    }
}
