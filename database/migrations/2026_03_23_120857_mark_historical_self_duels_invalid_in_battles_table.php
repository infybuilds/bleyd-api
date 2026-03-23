<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $selfDuelCondition = static function ($query): void {
            $query->whereColumn('user_id', 'challenger_id')
                ->orWhereColumn('player_profile_id', 'challenger_profile_id');
        };

        $gameOverSelfDuelCount = DB::table('battles')
            ->where($selfDuelCondition)
            ->where('status', 'game_over')
            ->count();

        if ($gameOverSelfDuelCount > 0) {
            Log::warning('Historical game_over self-duels detected and left unchanged.', [
                'count' => $gameOverSelfDuelCount,
            ]);
        }

        DB::table('battles')
            ->where($selfDuelCondition)
            ->where('status', '!=', 'game_over')
            ->update([
                'status' => 'invalid',
                'winner_profile_id' => null,
                'loser_profile_id' => null,
                'winner_user_id' => null,
                'loser_user_id' => null,
                'winner_validated' => false,
                'challenger_validated' => false,
                'result_conflict_count' => 0,
                'ended_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Irreversible cleanup migration: original statuses are not preserved.
    }
};
