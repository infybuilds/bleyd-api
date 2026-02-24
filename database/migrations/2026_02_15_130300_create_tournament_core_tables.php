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
        Schema::create('tournaments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organizer_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('tournament_categories')->nullOnDelete();
            $table->foreignId('type_id')->nullable()->constrained('tournament_types')->nullOnDelete();
            $table->foreignId('format_id')->nullable()->constrained('tournament_formats')->nullOnDelete();
            $table->unsignedBigInteger('winner_player_id')->nullable();

            $table->string('title');
            $table->string('summary')->nullable();
            $table->text('description')->nullable();
            $table->string('banner_path')->nullable();
            $table->enum('status', [
                'draft',
                'registration_open',
                'registration_closed',
                'ongoing',
                'completed',
                'cancelled',
            ])->default('draft');

            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();

            $table->unsignedInteger('max_players')->nullable();
            $table->boolean('has_placement_matches')->default(false);
            $table->unsignedInteger('placement_match_start')->nullable();
            $table->boolean('auto_assign_stations')->default(false);

            $table->foreignId('region_id')->nullable()->constrained('regions')->nullOnDelete();
            $table->foreignId('province_id')->nullable()->constrained('provinces')->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained('cities')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'format_id', 'starts_at'], 'tournaments_status_format_starts_idx');
            $table->index(['organizer_user_id', 'status'], 'tournaments_organizer_status_idx');
            $table->index(['region_id', 'province_id', 'city_id'], 'tournaments_location_idx');
        });

        Schema::create('tournament_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->unique()->constrained('tournaments')->cascadeOnDelete();
            $table->enum('registration_type', ['manual', 'open_signup'])->default('manual');
            $table->enum('fee_type', ['free', 'paid'])->default('free');
            $table->decimal('fee_amount', 8, 2)->nullable();
            $table->boolean('require_payment')->default(false);
            $table->boolean('require_check_in')->default(false);
            $table->unsignedInteger('check_in_duration')->nullable();
            $table->boolean('check_in_admin_only')->default(false);
            $table->dateTime('check_in_closed_at')->nullable();
            $table->boolean('is_tentative')->default(false);
            $table->string('timezone')->nullable();
            $table->dateTime('registration_start_at')->nullable();
            $table->timestamps();
        });

        Schema::create('tournament_players', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained('tournaments')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('tournament_categories')->nullOnDelete();
            $table->unsignedBigInteger('group_id')->nullable();

            $table->unsignedInteger('seed')->nullable();
            $table->enum('status', [
                'pending',
                'active',
                'disqualified',
                'cancelled',
                'denied',
                'inactive',
            ])->default('pending');

            $table->unsignedInteger('wins')->default(0);
            $table->unsignedInteger('losses')->default(0);
            $table->unsignedInteger('draws')->default(0);
            $table->unsignedInteger('column_num')->default(1);
            $table->unsignedInteger('table_order')->nullable();
            $table->unsignedInteger('group_number')->nullable();
            $table->unsignedInteger('final_rank')->nullable();
            $table->boolean('eliminated')->default(false);
            $table->enum('bracket', ['upper', 'lower'])->default('upper');
            $table->string('double_mode', 10)->nullable();
            $table->boolean('double_win')->default(false);
            $table->boolean('double_lose')->default(false);
            $table->decimal('score', 12, 6)->nullable();
            $table->dateTime('checked_in_at')->nullable();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('payment_proof_path')->nullable();
            $table->timestamps();

            $table->unique(['tournament_id', 'user_id'], 'tournament_players_tournament_user_unique');
            $table->index(['tournament_id', 'status', 'column_num'], 'tournament_players_status_column_idx');
            $table->index(['tournament_id', 'group_number'], 'tournament_players_group_number_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tournament_players');
        Schema::dropIfExists('tournament_registrations');
        Schema::dropIfExists('tournaments');
    }
};
