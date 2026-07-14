<?php

namespace App\Services\Ranking;

use App\Models\PlayerProfile;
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
        $includeUnranked = (bool) ($filters['include_unranked'] ?? false);
        $search = trim((string) ($filters['search'] ?? ''));

        if ($includeUnranked) {
            $this->ensureUnrankedScoresExist($board);
        }

        $regionId = (int) ($filters['region_id'] ?? 0);
        $provinceId = (int) ($filters['province_id'] ?? 0);
        $cityId = (int) ($filters['city_id'] ?? 0);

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
                ->orderBy('player_profiles.id')
                ->orderBy('ranking_scores.id');
        };

        $excludeStaffOwners = static function ($query): void {
            $query->whereIn('name', ['admin', 'moderator']);
        };

        // Filter by player blader name / first-last name, or the owner's email.
        // Applied to both the top-N cut and the paginated query so a match past
        // the default top-100 is still surfaced.
        $applySearch = static function ($query) use ($search): void {
            if ($search === '') {
                return;
            }

            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';

            $query->where(function ($inner) use ($like): void {
                $inner
                    ->where('player_profiles.blader_name', 'like', $like)
                    ->orWhere('player_profiles.first_name', 'like', $like)
                    ->orWhere('player_profiles.last_name', 'like', $like)
                    ->orWhereHas('playerProfile.owner', function ($ownerQuery) use ($like): void {
                        $ownerQuery
                            ->where('email', 'like', $like)
                            ->orWhere('blader_name', 'like', $like);
                    });
            });
        };

        // Filter ranking rows by the player's own location (PRD-48) so a viewer
        // can narrow the board to their region / province / city.
        $applyLocation = static function ($query) use ($regionId, $provinceId, $cityId): void {
            if ($regionId > 0) {
                $query->where('player_profiles.region_id', $regionId);
            }
            if ($provinceId > 0) {
                $query->where('player_profiles.province_id', $provinceId);
            }
            if ($cityId > 0) {
                $query->where('player_profiles.city_id', $cityId);
            }
        };

        $topScoreIds = RankingScore::query()
            ->join('player_profiles', 'player_profiles.id', '=', 'ranking_scores.player_profile_id')
            ->where('ranking_scores.leaderboard_id', $board->id)
            ->whereDoesntHave('playerProfile.owner.roles', $excludeStaffOwners)
            ->tap($applySearch)
            ->tap($applyLocation)
            ->tap($applyTiebreakers)
            ->limit(self::MAX_BOARD_SCORES)
            ->pluck('ranking_scores.id');

        return RankingScore::query()
            ->join('player_profiles', 'player_profiles.id', '=', 'ranking_scores.player_profile_id')
            ->select('ranking_scores.*', 'player_profiles.id as profile_reg_id')
            ->where('ranking_scores.leaderboard_id', $board->id)
            ->whereDoesntHave('playerProfile.owner.roles', $excludeStaffOwners)
            ->tap($applySearch)
            ->tap($applyLocation)
            ->when(
                $topScoreIds->isNotEmpty(),
                fn ($query) => $query->whereIn('ranking_scores.id', $topScoreIds->all()),
                fn ($query) => $query->whereRaw('1 = 0')
            )
            ->with(['playerProfile.city', 'playerProfile.province', 'playerProfile.owner'])
            ->tap($applyTiebreakers)
            ->cursorPaginate($perPage);
    }

    /**
     * Total players eligible to appear on any leaderboard: distinct non-staff
     * player profiles. Matches the staff-owner exclusion applied to the board
     * itself so the count and the list agree.
     */
    public function countRankablePlayers(): int
    {
        return PlayerProfile::query()
            ->whereDoesntHave('owner.roles', function ($query): void {
                $query->whereIn('name', ['admin', 'moderator']);
            })
            ->count();
    }

    private function ensureUnrankedScoresExist(RankingBoard $board): void
    {
        $now = now();

        PlayerProfile::query()
            ->select(['player_profiles.id', 'player_profiles.user_id'])
            ->whereDoesntHave('owner.roles', function ($query): void {
                $query->whereIn('name', ['admin', 'moderator']);
            })
            ->whereDoesntHave('rankingScores', function ($query) use ($board): void {
                $query->where('leaderboard_id', (int) $board->id);
            })
            ->orderBy('player_profiles.id')
            ->chunkById(500, function ($profiles) use ($board, $now): void {
                $rows = $profiles->map(fn ($profile): array => [
                    'leaderboard_id' => (int) $board->id,
                    'user_id' => $profile->user_id !== null ? (int) $profile->user_id : null,
                    'player_profile_id' => (int) $profile->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();

                if ($rows !== []) {
                    RankingScore::query()->insertOrIgnore($rows);
                }
            }, 'player_profiles.id', 'id');
    }
}
