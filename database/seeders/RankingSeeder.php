<?php

namespace Database\Seeders;

use App\Models\RankingBoard;
use App\Models\RankingType;
use Illuminate\Database\Seeder;

class RankingSeeder extends Seeder
{
    /**
     * Guarantee the duel ranking board exists independently of battle history.
     *
     * Mirrors BattleFinalizationService::ensureDuelRankingRuleset so a seeded
     * board and a lazily-created one share the same unique keys and never
     * duplicate. Idempotent: re-running creates nothing new.
     */
    public function run(): void
    {
        $ruleset = RankingType::query()->firstOrCreate(
            ['code' => 'duel_ranking'],
            [
                'name' => 'Duel Ranking',
                'source_domain' => 'battle',
                'is_active' => true,
            ],
        );

        RankingBoard::query()->firstOrCreate(
            [
                'ruleset_id' => $ruleset->id,
                'scope_level' => 'global',
                'region_id' => null,
                'province_id' => null,
                'city_id' => null,
                'barangay_id' => null,
                'season_key' => null,
            ],
            [
                'is_active' => true,
                'starts_at' => null,
                'ends_at' => null,
            ],
        );
    }
}
