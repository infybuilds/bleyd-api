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
        Schema::create('ranking_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->enum('source_domain', ['battle', 'tournament', 'mixed']);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['source_domain', 'is_active'], 'ranking_types_domain_active_idx');
        });

        Schema::create('ranking_boards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ruleset_id')->constrained('ranking_types')->cascadeOnDelete();
            $table->enum('scope_level', ['global', 'region', 'province', 'city', 'barangay']);
            $table->foreignId('region_id')->nullable()->constrained('regions')->nullOnDelete();
            $table->foreignId('province_id')->nullable()->constrained('provinces')->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained('cities')->nullOnDelete();
            $table->foreignId('barangay_id')->nullable()->constrained('barangays')->nullOnDelete();
            $table->string('season_key')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['ruleset_id', 'scope_level', 'is_active'], 'ranking_boards_ruleset_scope_active_idx');
            $table->index(
                ['region_id', 'province_id', 'city_id', 'barangay_id', 'is_active'],
                'ranking_boards_location_active_idx'
            );
        });

        Schema::create('ranking_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leaderboard_id')->constrained('ranking_boards')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('points', 12, 2)->default(0);
            $table->unsignedInteger('wins')->default(0);
            $table->unsignedInteger('losses')->default(0);
            $table->unsignedInteger('draws')->default(0);
            $table->unsignedInteger('matches_played')->default(0);
            $table->unsignedInteger('win_streak')->default(0);
            $table->unsignedInteger('rank_position')->nullable();
            $table->dateTime('last_activity_at')->nullable();
            $table->timestamps();

            $table->unique(['leaderboard_id', 'user_id'], 'ranking_scores_leaderboard_user_unique');
            $table->index(['leaderboard_id', 'rank_position'], 'ranking_scores_leaderboard_rank_idx');
            $table->index(['leaderboard_id', 'points'], 'ranking_scores_leaderboard_points_idx');
        });

        Schema::create('ranking_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leaderboard_id')->constrained('ranking_boards')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('source_type', ['battle', 'tournament_match', 'tournament_result', 'manual_adjustment']);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->decimal('points_delta', 12, 2);
            $table->dateTime('occurred_at');
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['leaderboard_id', 'occurred_at'], 'ranking_history_leaderboard_occurred_idx');
            $table->index(['source_type', 'source_id', 'user_id'], 'ranking_history_source_user_idx');
            $table->unique(
                ['leaderboard_id', 'source_type', 'source_id', 'user_id'],
                'ranking_history_leaderboard_source_user_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ranking_history');
        Schema::dropIfExists('ranking_scores');
        Schema::dropIfExists('ranking_boards');
        Schema::dropIfExists('ranking_types');
    }
};
