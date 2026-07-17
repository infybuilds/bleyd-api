<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PRD-29: snapshot the profile that INITIATED the charge. Set only for child-initiated
     * transactions; the wallet owner (user_id) stays the parent (PRD-10 invariant). Its presence
     * is the durable "child-initiated" marker — never nulled, so attribution survives graduation.
     */
    public function up(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table): void {
            $table->foreignId('player_profile_id')
                ->nullable()
                ->after('actor_user_id')
                ->constrained('player_profiles')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('player_profile_id');
        });
    }
};
