<?php

namespace Tests\Feature;

use App\Models\RankingBoard;
use App\Models\RankingType;
use Database\Seeders\RankingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RankingSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_duel_ranking_type_and_global_board(): void
    {
        $this->seed(RankingSeeder::class);

        $type = RankingType::query()->where('code', 'duel_ranking')->first();
        $this->assertNotNull($type);
        $this->assertTrue((bool) $type->is_active);

        $board = RankingBoard::query()
            ->where('ruleset_id', $type->id)
            ->where('scope_level', 'global')
            ->first();
        $this->assertNotNull($board);
        $this->assertTrue((bool) $board->is_active);
    }

    public function test_is_idempotent_across_reruns(): void
    {
        $this->seed(RankingSeeder::class);
        $this->seed(RankingSeeder::class);

        $this->assertSame(1, RankingType::query()->where('code', 'duel_ranking')->count());
        $this->assertSame(1, RankingBoard::query()->where('scope_level', 'global')->count());
    }
}
