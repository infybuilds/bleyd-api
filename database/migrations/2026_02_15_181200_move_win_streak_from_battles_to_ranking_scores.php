<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('ranking_scores') && ! Schema::hasColumn('ranking_scores', 'win_streak')) {
            Schema::table('ranking_scores', function (Blueprint $table): void {
                $table->unsignedInteger('win_streak')->default(0)->after('matches_played');
            });
        }

        if (Schema::hasTable('battles') && Schema::hasColumn('battles', 'win_streak')) {
            Schema::table('battles', function (Blueprint $table): void {
                $table->dropColumn('win_streak');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('battles') && ! Schema::hasColumn('battles', 'win_streak')) {
            Schema::table('battles', function (Blueprint $table): void {
                $table->unsignedInteger('win_streak')->default(1)->after('challenger_validated');
            });
        }

        if (Schema::hasTable('ranking_scores') && Schema::hasColumn('ranking_scores', 'win_streak')) {
            Schema::table('ranking_scores', function (Blueprint $table): void {
                $table->dropColumn('win_streak');
            });
        }

        // Keep legacy fallback default when rolling back.
        if (Schema::hasTable('battles') && Schema::hasColumn('battles', 'status')) {
            DB::table('battles')
                ->where('status', 'game_over')
                ->update(['win_streak' => 1]);
        }
    }
};
