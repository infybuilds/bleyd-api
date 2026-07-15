<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * PRD-53: before the generation fix, a double-stage (group → single-elimination
     * finals) tournament could spawn placement (consolation) matches whose feeder
     * matches were byes. With no real losers to fill them, they sit "pending" with
     * both participants null forever — a stuck "TBD vs TBD" box that also stops the
     * bracket from ever reading as complete.
     *
     * On a finished (completed/cancelled) tournament no further matches are played,
     * so such a placement match can never be filled. Remove those dead rows. Legit
     * placement matches (any participant assigned, or completed) and matches on live
     * tournaments are untouched.
     */
    public function up(): void
    {
        DB::table('tournament_matches')
            ->whereNotNull('placement_match_for')
            ->whereNull('participant1_id')
            ->whereNull('participant2_id')
            ->where('status', '!=', 'completed')
            ->whereIn('tournament_id', function ($query): void {
                $query->select('id')
                    ->from('tournaments')
                    ->whereIn('status', ['completed', 'cancelled']);
            })
            ->delete();
    }

    /**
     * Irreversible data cleanup — the removed placement matches carried no result
     * and could never be filled, so there is nothing to restore.
     */
    public function down(): void
    {
        //
    }
};
