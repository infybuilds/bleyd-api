<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('ranking_types') || ! Schema::hasTable('ranking_boards')) {
            return;
        }

        DB::transaction(function (): void {
            $now = now();

            $duelRankingId = null;
            $duelRanking = DB::table('ranking_types')->where('code', 'duel_ranking')->first();
            $battleGlobal = DB::table('ranking_types')->where('code', 'battle_global')->first();

            if ($battleGlobal && ! $duelRanking) {
                DB::table('ranking_types')
                    ->where('id', $battleGlobal->id)
                    ->update([
                        'code' => 'duel_ranking',
                        'name' => 'Duel Ranking',
                        'source_domain' => 'battle',
                        'is_active' => true,
                        'updated_at' => $now,
                    ]);
                $duelRankingId = (int) $battleGlobal->id;
            } elseif ($duelRanking) {
                $duelRankingId = (int) $duelRanking->id;
            }

            if ($battleGlobal && isset($duelRankingId) && (int) $battleGlobal->id !== (int) $duelRankingId) {
                DB::table('ranking_boards')
                    ->where('ruleset_id', (int) $battleGlobal->id)
                    ->update(['ruleset_id' => $duelRankingId]);

                DB::table('ranking_types')
                    ->where('id', (int) $battleGlobal->id)
                    ->delete();
            }

            if ($duelRankingId !== null) {
                DB::table('ranking_types')
                    ->where('id', $duelRankingId)
                    ->update([
                        'name' => 'Duel Ranking',
                        'source_domain' => 'battle',
                        'is_active' => true,
                        'updated_at' => $now,
                    ]);
            }

            $tournamentRankingId = null;
            $tournamentRanking = DB::table('ranking_types')->where('code', 'tournament_ranking')->first();
            $tournamentGlobal = DB::table('ranking_types')->where('code', 'tournament_global')->first();

            if ($tournamentGlobal && ! $tournamentRanking) {
                DB::table('ranking_types')
                    ->where('id', (int) $tournamentGlobal->id)
                    ->update([
                        'code' => 'tournament_ranking',
                        'name' => 'Tournament Ranking',
                        'source_domain' => 'tournament',
                        'is_active' => true,
                        'updated_at' => $now,
                    ]);
                $tournamentRankingId = (int) $tournamentGlobal->id;
            } elseif ($tournamentRanking) {
                $tournamentRankingId = (int) $tournamentRanking->id;
            }

            if ($tournamentGlobal && isset($tournamentRankingId) && (int) $tournamentGlobal->id !== (int) $tournamentRankingId) {
                DB::table('ranking_boards')
                    ->where('ruleset_id', (int) $tournamentGlobal->id)
                    ->update(['ruleset_id' => $tournamentRankingId]);

                DB::table('ranking_types')
                    ->where('id', (int) $tournamentGlobal->id)
                    ->delete();
            }

            $deprecatedTournamentTypeIds = DB::table('ranking_types')
                ->whereIn('code', ['tournament_region', 'tournament_city', 'tournament_barangay'])
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if ($deprecatedTournamentTypeIds !== []) {
                if ($tournamentRankingId === null) {
                    $tournamentRankingId = (int) DB::table('ranking_types')->insertGetId([
                        'code' => 'tournament_ranking',
                        'name' => 'Tournament Ranking',
                        'source_domain' => 'tournament',
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                DB::table('ranking_boards')
                    ->whereIn('ruleset_id', $deprecatedTournamentTypeIds)
                    ->update(['ruleset_id' => $tournamentRankingId]);

                DB::table('ranking_types')
                    ->whereIn('id', $deprecatedTournamentTypeIds)
                    ->delete();
            }

            if ($tournamentRankingId !== null) {
                DB::table('ranking_types')
                    ->where('id', $tournamentRankingId)
                    ->update([
                        'name' => 'Tournament Ranking',
                        'source_domain' => 'tournament',
                        'is_active' => true,
                        'updated_at' => $now,
                    ]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('ranking_types')) {
            return;
        }

        DB::transaction(function (): void {
            $now = now();

            $duelRanking = DB::table('ranking_types')->where('code', 'duel_ranking')->first();
            $battleGlobal = DB::table('ranking_types')->where('code', 'battle_global')->first();

            if ($duelRanking && ! $battleGlobal) {
                DB::table('ranking_types')
                    ->where('id', (int) $duelRanking->id)
                    ->update([
                        'code' => 'battle_global',
                        'name' => 'Battle Global',
                        'source_domain' => 'battle',
                        'updated_at' => $now,
                    ]);
            }

            $tournamentRanking = DB::table('ranking_types')->where('code', 'tournament_ranking')->first();
            $tournamentGlobal = DB::table('ranking_types')->where('code', 'tournament_global')->first();

            if ($tournamentRanking && ! $tournamentGlobal) {
                DB::table('ranking_types')
                    ->where('id', (int) $tournamentRanking->id)
                    ->update([
                        'code' => 'tournament_global',
                        'name' => 'Tournament Global',
                        'source_domain' => 'tournament',
                        'updated_at' => $now,
                    ]);
            }

            $legacyTournamentTypes = [
                ['code' => 'tournament_region', 'name' => 'Tournament Region'],
                ['code' => 'tournament_city', 'name' => 'Tournament City'],
                ['code' => 'tournament_barangay', 'name' => 'Tournament Barangay'],
            ];

            foreach ($legacyTournamentTypes as $type) {
                $exists = DB::table('ranking_types')->where('code', $type['code'])->exists();
                if (! $exists) {
                    DB::table('ranking_types')->insert([
                        'code' => $type['code'],
                        'name' => $type['name'],
                        'source_domain' => 'tournament',
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        });
    }
};
