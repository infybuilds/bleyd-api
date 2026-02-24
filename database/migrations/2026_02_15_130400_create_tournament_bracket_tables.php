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
        Schema::create('tournament_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained('tournaments')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();

            $table->index(['tournament_id', 'name'], 'tournament_groups_tournament_name_idx');
        });

        Schema::create('tournament_group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('tournament_groups')->cascadeOnDelete();
            $table->foreignId('player_id')->constrained('tournament_players')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['group_id', 'player_id'], 'tournament_group_members_group_player_unique');
            $table->index(['player_id', 'group_id'], 'tournament_group_members_player_group_idx');
        });

        Schema::create('tournament_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained('tournaments')->cascadeOnDelete();
            $table->unsignedInteger('round_number');
            $table->string('group_name')->nullable();
            $table->enum('bracket', ['upper', 'lower'])->nullable();
            $table->string('bracket_type')->nullable();
            $table->unsignedInteger('group_number')->nullable();
            $table->timestamps();

            $table->index(
                ['tournament_id', 'bracket_type', 'group_number', 'round_number'],
                'tournament_rounds_tournament_bracket_group_round_idx'
            );
        });

        Schema::create('tournament_stations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained('tournaments')->cascadeOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tournament_id', 'is_active'], 'tournament_stations_tournament_active_idx');
        });

        Schema::create('tournament_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained('tournaments')->cascadeOnDelete();
            $table->foreignId('round_id')->nullable()->constrained('tournament_rounds')->nullOnDelete();
            $table->foreignId('station_id')->nullable()->constrained('tournament_stations')->nullOnDelete();

            $table->foreignId('participant1_id')->nullable()->constrained('tournament_players')->nullOnDelete();
            $table->foreignId('participant2_id')->nullable()->constrained('tournament_players')->nullOnDelete();
            $table->foreignId('winner_player_id')->nullable()->constrained('tournament_players')->nullOnDelete();

            $table->enum('result', ['p1', 'p2', 'draw', 'bye'])->nullable();
            $table->integer('participant1_score')->nullable();
            $table->integer('participant2_score')->nullable();

            $table->unsignedBigInteger('next_match_id')->nullable();
            $table->unsignedBigInteger('loser_next_match_id')->nullable();

            $table->unsignedInteger('match_number')->nullable();
            $table->unsignedInteger('placement_match_for')->nullable();
            $table->boolean('is_bye')->default(false);
            $table->enum('status', ['pending', 'ongoing', 'completed'])->default('pending');
            $table->dateTime('scheduled_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->foreign('next_match_id', 'tournament_matches_next_match_fk')
                ->references('id')
                ->on('tournament_matches')
                ->nullOnDelete();

            $table->foreign('loser_next_match_id', 'tournament_matches_loser_next_match_fk')
                ->references('id')
                ->on('tournament_matches')
                ->nullOnDelete();

            $table->index(['tournament_id', 'round_id', 'status'], 'tournament_matches_tournament_round_status_idx');
            $table->index('next_match_id', 'tournament_matches_next_match_idx');
            $table->index('loser_next_match_id', 'tournament_matches_loser_next_match_idx');
        });

        Schema::create('tournament_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained('tournaments')->cascadeOnDelete();
            $table->foreignId('participant_id')->constrained('tournament_players')->cascadeOnDelete();
            $table->unsignedInteger('placement');
            $table->timestamps();

            $table->unique(['tournament_id', 'participant_id'], 'tournament_results_tournament_participant_unique');
            $table->unique(['tournament_id', 'placement'], 'tournament_results_tournament_placement_unique');
            $table->index(['tournament_id', 'placement'], 'tournament_results_tournament_placement_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tournament_results');
        Schema::dropIfExists('tournament_matches');
        Schema::dropIfExists('tournament_stations');
        Schema::dropIfExists('tournament_rounds');
        Schema::dropIfExists('tournament_group_members');
        Schema::dropIfExists('tournament_groups');
    }
};
