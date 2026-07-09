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
        Schema::table('tournament_registrations', function (Blueprint $table): void {
            // PRD-17: when true, a self-join creates a pending (requested) player and the
            // organizer must approve before the registration fee is charged.
            $table->boolean('require_approval')->default(false)->after('require_payment');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournament_registrations', function (Blueprint $table): void {
            $table->dropColumn('require_approval');
        });
    }
};
