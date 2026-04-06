<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->ensureMissingAccountProfilesForLegacyTournamentPlayers();
        $this->backfillLegacyTournamentPlayerProfiles();

        Schema::table('tournament_players', function (Blueprint $table): void {
            $table->dropUnique('tournament_players_tournament_user_unique');
            $table->index(['tournament_id', 'user_id'], 'tournament_players_tournament_user_idx');
        });
    }

    public function down(): void
    {
        $hasDuplicateTournamentUserRows = DB::table('tournament_players')
            ->select(['tournament_id', 'user_id'])
            ->groupBy('tournament_id', 'user_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicateTournamentUserRows) {
            throw new \RuntimeException(
                'Cannot restore tournament_players_tournament_user_unique while multiple profiles per owner exist.'
            );
        }

        Schema::table('tournament_players', function (Blueprint $table): void {
            $table->dropIndex('tournament_players_tournament_user_idx');
            $table->unique(['tournament_id', 'user_id'], 'tournament_players_tournament_user_unique');
        });
    }

    private function ensureMissingAccountProfilesForLegacyTournamentPlayers(): void
    {
        $legacyUserIds = DB::table('tournament_players')
            ->whereNull('player_profile_id')
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id')
            ->map(static fn (mixed $userId): int => (int) $userId)
            ->filter(static fn (int $userId): bool => $userId > 0)
            ->values()
            ->all();

        if ($legacyUserIds === []) {
            return;
        }

        $existingProfileUserIds = DB::table('player_profiles')
            ->whereIn('user_id', $legacyUserIds)
            ->pluck('user_id')
            ->map(static fn (mixed $userId): int => (int) $userId)
            ->all();

        $missingUserIds = array_values(array_diff($legacyUserIds, $existingProfileUserIds));

        if ($missingUserIds === []) {
            return;
        }

        $timestamp = now();

        DB::table('users')
            ->leftJoin('user_addresses', 'user_addresses.user_id', '=', 'users.id')
            ->whereIn('users.id', $missingUserIds)
            ->orderBy('users.id')
            ->select([
                'users.id',
                'users.blader_name',
                'users.first_name',
                'users.last_name',
                'users.gender',
                'users.birthday',
                'users.profile_image_path',
                'user_addresses.region_id',
                'user_addresses.province_id',
                'user_addresses.city_id',
            ])
            ->chunk(200, function ($users) use ($timestamp): void {
                $rows = [];

                foreach ($users as $user) {
                    $rows[] = [
                        'owner_user_id' => (int) $user->id,
                        'user_id' => (int) $user->id,
                        'child_profile_id' => null,
                        'kind' => 'account',
                        'blader_name' => (string) $user->blader_name,
                        'first_name' => (string) $user->first_name,
                        'last_name' => (string) $user->last_name,
                        'gender' => (string) $user->gender,
                        'birthday' => $user->birthday,
                        'region_id' => $user->region_id,
                        'province_id' => $user->province_id,
                        'city_id' => $user->city_id,
                        'profile_image_path' => $user->profile_image_path,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ];
                }

                if ($rows !== []) {
                    DB::table('player_profiles')->insert($rows);
                }
            });
    }

    private function backfillLegacyTournamentPlayerProfiles(): void
    {
        $profileIdsByUserId = DB::table('player_profiles')
            ->whereNotNull('user_id')
            ->pluck('id', 'user_id');

        foreach ($profileIdsByUserId as $userId => $profileId) {
            DB::table('tournament_players')
                ->where('user_id', (int) $userId)
                ->whereNull('player_profile_id')
                ->update([
                    'player_profile_id' => (int) $profileId,
                    'updated_at' => now(),
                ]);
        }
    }
};
