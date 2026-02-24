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
        Schema::create('battles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('challenger_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('winner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('loser_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('battle_code', 20)->nullable()->unique();
            $table->enum('status', [
                'pending',
                'ready',
                'ongoing',
                'finalizing',
                'game_over',
                'declined',
                'invalid',
                'cancelled',
                'reported',
            ])->default('pending');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('mode', 100)->nullable();
            $table->unsignedInteger('score')->nullable();
            $table->boolean('winner_validated')->default(false);
            $table->boolean('challenger_validated')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'challenger_id', 'status'], 'battles_user_challenger_status_idx');
            $table->index(['winner_user_id', 'loser_user_id'], 'battles_winner_loser_idx');
            $table->index(['status', 'created_at'], 'battles_status_created_idx');
        });

        Schema::create('incident_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('reported_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('source_type', ['battle', 'tournament_match', 'tournament', 'profile', 'other']);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('category', 60);
            $table->enum('status', ['open', 'under_review', 'resolved', 'rejected', 'closed'])->default('open');
            $table->enum('severity', ['low', 'medium', 'high', 'critical'])->default('medium');
            $table->text('details')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['source_type', 'source_id'], 'incident_reports_source_idx');
            $table->index(['status', 'severity', 'created_at'], 'incident_reports_status_severity_created_idx');
            $table->index(['reporter_user_id', 'reported_user_id'], 'incident_reports_reporter_reported_idx');
        });

        Schema::create('incident_report_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->constrained('incident_reports')->cascadeOnDelete();
            $table->foreignId('author_user_id')->constrained('users')->cascadeOnDelete();
            $table->text('comment');
            $table->boolean('is_internal')->default(true);
            $table->timestamps();

            $table->index(['report_id', 'created_at'], 'incident_report_comments_report_created_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('incident_report_comments');
        Schema::dropIfExists('incident_reports');
        Schema::dropIfExists('battles');
    }
};
