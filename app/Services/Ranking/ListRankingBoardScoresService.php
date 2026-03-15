<?php

namespace App\Services\Ranking;

use App\Models\RankingBoard;
use App\Models\RankingScore;
use App\Models\User;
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
        $includeUnranked = (bool) ($filters['include_unranked'] ?? false);

        if ($includeUnranked) {
            $this->ensureUnrankedScoresExist($board);
        }

        $qualifiedSortBy = str_contains($sortBy, '.') ? $sortBy : "ranking_scores.{$sortBy}";

        $applyTiebreakers = static function ($query) use ($qualifiedSortBy, $sortDir): void {
            $query->orderBy($qualifiedSortBy, $sortDir);
            // Always apply canonical tiebreaker chain matching recalculateBoardRanks
            if ($qualifiedSortBy !== 'ranking_scores.points') {
                $query->orderByDesc('ranking_scores.points');
            }
            $query
                ->orderByDesc('ranking_scores.wins')
                ->orderBy('ranking_scores.losses')
                ->orderByDesc('ranking_scores.last_activity_at')
                ->orderBy('users.id')
                ->orderBy('ranking_scores.id');
        };

        $topScoreIds = RankingScore::query()
            ->join('users', 'users.id', '=', 'ranking_scores.user_id')
            ->where('ranking_scores.leaderboard_id', $board->id)
            ->tap($applyTiebreakers)
            ->limit(self::MAX_BOARD_SCORES)
            ->pluck('ranking_scores.id');

        return RankingScore::query()
            ->join('users', 'users.id', '=', 'ranking_scores.user_id')
            ->select('ranking_scores.*', 'users.id as user_reg_id')
            ->where('ranking_scores.leaderboard_id', $board->id)
            ->when(
                $topScoreIds->isNotEmpty(),
                fn ($query) => $query->whereIn('ranking_scores.id', $topScoreIds->all()),
                fn ($query) => $query->whereRaw('1 = 0')
            )
            ->with(['user.address.city', 'user.address.province'])
            ->tap($applyTiebreakers)
            ->cursorPaginate($perPage);
    }

    private function ensureUnrankedScoresExist(RankingBoard $board): void
    {
        $now = now();

        User::query()
            ->select('users.id')
            ->whereDoesntHave('roles', function ($query): void {
                $query->whereIn('name', ['admin', 'moderator']);
            })
            ->whereDoesntHave('rankingScores', function ($query) use ($board): void {
                $query->where('leaderboard_id', (int) $board->id);
            })
            ->orderBy('users.id')
            ->chunkById(500, function ($users) use ($board, $now): void {
                $rows = $users->map(fn ($user): array => [
                    'leaderboard_id' => (int) $board->id,
                    'user_id' => (int) $user->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();

                if ($rows !== []) {
                    RankingScore::query()->insertOrIgnore($rows);
                }
            }, 'id');
    }
}
