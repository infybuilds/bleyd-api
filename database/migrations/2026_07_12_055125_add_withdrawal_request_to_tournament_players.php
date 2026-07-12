<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PRD-28: a player's self-withdrawal becomes a REQUEST the organizer approves, instead of an
     * instant delete+refund. Kept separate from the check-in `status` column to avoid overloading
     * it (same caution as PRD-17's approval_status).
     */
    public function up(): void
    {
        Schema::table('tournament_players', function (Blueprint $table): void {
            $table->string('withdrawal_status')->default('none')->after('status');
            $table->timestamp('withdrawal_requested_at')->nullable()->after('withdrawal_status');
            $table->string('withdrawal_reason', 500)->nullable()->after('withdrawal_requested_at');
            $table->foreignId('withdrawal_reviewed_by')->nullable()->after('withdrawal_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('withdrawal_reviewed_at')->nullable()->after('withdrawal_reviewed_by');
        });
    }

    public function down(): void
    {
        Schema::table('tournament_players', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('withdrawal_reviewed_by');
            $table->dropColumn([
                'withdrawal_status',
                'withdrawal_requested_at',
                'withdrawal_reason',
                'withdrawal_reviewed_at',
            ]);
        });
    }
};
