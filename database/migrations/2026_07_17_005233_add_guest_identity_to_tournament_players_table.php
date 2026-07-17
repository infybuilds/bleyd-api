<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tournament_players', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->string('participant_type', 20)->default('registered')->after('player_profile_id');
            $table->string('guest_blader_name')->nullable()->after('participant_type');
            $table->string('guest_blader_name_normalized')->nullable()->after('guest_blader_name');
            $table->foreignId('added_by_user_id')
                ->nullable()
                ->after('guest_blader_name_normalized')
                ->constrained('users')
                ->nullOnDelete();
            $table->unique(
                ['tournament_id', 'guest_blader_name_normalized'],
                'tournament_players_tournament_guest_name_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('tournament_players')->whereNull('user_id')->delete();

        Schema::table('tournament_players', function (Blueprint $table): void {
            $table->dropUnique('tournament_players_tournament_guest_name_unique');
            $table->dropConstrainedForeignId('added_by_user_id');
            $table->dropColumn([
                'participant_type',
                'guest_blader_name',
                'guest_blader_name_normalized',
            ]);
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};
