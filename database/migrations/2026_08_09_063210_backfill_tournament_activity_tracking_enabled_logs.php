<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('tournaments')
            ->select('id')
            ->orderBy('id')
            ->chunkById(500, function (Collection $tournaments): void {
                $trackedAt = now();
                $rows = $tournaments->map(fn (object $tournament): array => [
                    'tournament_id' => $tournament->id,
                    'actor_user_id' => null,
                    'actor_name' => 'Bleyd system',
                    'actor_role' => null,
                    'category' => 'tournament',
                    'action' => 'tournament.activity_tracking_enabled',
                    'description' => 'Tournament activity tracking was enabled.',
                    'metadata' => null,
                    'created_at' => $trackedAt,
                ])->all();

                DB::table('tournament_activity_logs')->insert($rows);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('tournament_activity_logs')
            ->where('action', 'tournament.activity_tracking_enabled')
            ->delete();
    }
};
