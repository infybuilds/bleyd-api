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
        Schema::create('tournament_swiss_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->unique()->constrained('tournaments')->cascadeOnDelete();
            $table->decimal('points_match_win', 8, 2)->default(1.0);
            $table->decimal('points_match_tie', 8, 2)->default(0.5);
            $table->decimal('points_game_win', 8, 2)->default(0.0);
            $table->decimal('points_game_tie', 8, 2)->default(0.0);
            $table->decimal('points_bye', 8, 2)->default(1.0);
            $table->unsignedInteger('total_rounds')->nullable();
            $table->timestamps();
        });

        Schema::create('tournament_round_robin_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->unique()->constrained('tournaments')->cascadeOnDelete();
            $table->unsignedInteger('rounds_per_opponent')->default(1);
            $table->string('ranking_mode')->default('match_wins');
            $table->decimal('points_match_win', 6, 2)->default(1.0);
            $table->decimal('points_match_tie', 6, 2)->default(0.5);
            $table->decimal('points_game_win', 6, 2)->default(0.0);
            $table->decimal('points_game_tie', 6, 2)->default(0.0);
            $table->decimal('points_bye', 6, 2)->default(1.0);
            $table->timestamps();
        });

        Schema::create('tournament_double_elim_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->unique()->constrained('tournaments')->cascadeOnDelete();
            $table->boolean('split_participants')->default(false);
            $table->string('grand_finals_mode')->default('reset');
            $table->timestamps();
        });

        Schema::create('tournament_double_stage_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->unique()->constrained('tournaments')->cascadeOnDelete();
            $table->unsignedInteger('group_size')->default(4);
            $table->unsignedInteger('advance_per_group')->default(2);
            $table->foreignId('group_stage_format_id')->nullable()->constrained('tournament_formats')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tournament_double_stage_settings');
        Schema::dropIfExists('tournament_double_elim_settings');
        Schema::dropIfExists('tournament_round_robin_settings');
        Schema::dropIfExists('tournament_swiss_settings');
    }
};
