<?php

namespace App\Services\Ranking;

use App\Models\RankingBoard;
use App\Models\RankingScore;
use App\Models\User;

class GetPublicBladerProfileService
{
    /**
     * Resolve the active global duel ranking board and return the user's
     * ranking score on it, or null when no board or score exists.
     *
     * The User model instance is mutated in-place to eager-load the address
     * relationship so the caller can read city/province without an extra query.
     */
    public function handle(User $user): ?RankingScore
    {
        $user->loadMissing(['address.city', 'address.province']);

        $board = RankingBoard::query()
            ->whereHas('ruleset', fn ($q) => $q->where('code', 'duel_ranking'))
            ->where('is_active', true)
            ->where('scope_level', 'global')
            ->first();

        if (! $board) {
            return null;
        }

        return RankingScore::query()
            ->where('user_id', $user->id)
            ->where('leaderboard_id', $board->id)
            ->first();
    }
}
