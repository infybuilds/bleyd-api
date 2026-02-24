<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tournament_players', function (Blueprint $table) {
            $table->foreign('group_id', 'tournament_players_group_fk')
                ->references('id')
                ->on('tournament_groups')
                ->nullOnDelete();
        });

        Schema::table('tournaments', function (Blueprint $table) {
            $table->foreign('winner_player_id', 'tournaments_winner_player_fk')
                ->references('id')
                ->on('tournament_players')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropForeign('tournaments_winner_player_fk');
        });

        Schema::table('tournament_players', function (Blueprint $table) {
            $table->dropForeign('tournament_players_group_fk');
        });
    }
};
