<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournament_swiss_settings', function (Blueprint $table) {
            $table->string('ranking_mode')->default('standings_points')->after('points_bye');
            $table->string('tie_break_1')->default('game_set_wins')->after('ranking_mode');
            $table->string('tie_break_2')->default('game_set_difference')->after('tie_break_1');
            $table->string('tie_break_3')->default('median_buchholz')->after('tie_break_2');
        });

        Schema::table('tournament_round_robin_settings', function (Blueprint $table) {
            $table->string('tie_break_1')->default('wins_vs_tied_participants')->after('ranking_mode');
            $table->string('tie_break_2')->default('game_set_wins')->after('tie_break_1');
            $table->string('tie_break_3')->default('standings_points')->after('tie_break_2');
        });
    }

    public function down(): void
    {
        Schema::table('tournament_swiss_settings', function (Blueprint $table) {
            $table->dropColumn(['ranking_mode', 'tie_break_1', 'tie_break_2', 'tie_break_3']);
        });

        Schema::table('tournament_round_robin_settings', function (Blueprint $table) {
            $table->dropColumn(['tie_break_1', 'tie_break_2', 'tie_break_3']);
        });
    }
};
