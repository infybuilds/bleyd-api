<?php

namespace App\Services\Ranking;

use App\Models\PlayerProfile;
use App\Models\RankingBoard;
use App\Models\RankingScore;

class GetPublicBladerProfileService
{
    /**
     * Resolve the active global duel ranking board and return the profile's
     * ranking score on it, or null when no board or score exists.
     */
    public function handle(PlayerProfile $playerProfile): ?RankingScore
    {
        $playerProfile->loadMissing(['city', 'province']);

        $board = RankingBoard::query()
            ->whereHas('ruleset', fn ($q) => $q->where('code', 'duel_ranking'))
            ->where('is_active', true)
            ->where('scope_level', 'global')
            ->first();

        if (! $board) {
            return null;
        }

        return RankingScore::query()
            ->where('player_profile_id', $playerProfile->id)
            ->where('leaderboard_id', $board->id)
            ->first();
    }
}
