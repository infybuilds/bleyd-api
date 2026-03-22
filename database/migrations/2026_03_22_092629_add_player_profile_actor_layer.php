<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('child_profiles', function (Blueprint $table): void {
            $table->foreignId('region_id')->nullable()->after('birthday')->constrained('regions')->nullOnDelete();
            $table->foreignId('province_id')->nullable()->after('region_id')->constrained('provinces')->nullOnDelete();
            $table->foreignId('city_id')->nullable()->after('province_id')->constrained('cities')->nullOnDelete();
            $table->string('profile_image_path')->nullable()->after('city_id');
        });

        Schema::create('player_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('child_profile_id')->nullable()->constrained('child_profiles')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->string('blader_name')->unique();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('gender', 32);
            $table->date('birthday')->nullable();
            $table->foreignId('region_id')->nullable()->constrained('regions')->nullOnDelete();
            $table->foreignId('province_id')->nullable()->constrained('provinces')->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained('cities')->nullOnDelete();
            $table->string('profile_image_path')->nullable();
            $table->timestamps();

            $table->unique('user_id');
            $table->unique('child_profile_id');
            $table->index(['owner_user_id', 'kind'], 'player_profiles_owner_kind_idx');
        });

        Schema::table('battles', function (Blueprint $table): void {
            $table->foreignId('player_profile_id')->nullable()->after('user_id')->constrained('player_profiles')->cascadeOnDelete();
            $table->foreignId('challenger_profile_id')->nullable()->after('challenger_id')->constrained('player_profiles')->cascadeOnDelete();
            $table->foreignId('winner_profile_id')->nullable()->after('winner_user_id')->constrained('player_profiles')->nullOnDelete();
            $table->foreignId('loser_profile_id')->nullable()->after('loser_user_id')->constrained('player_profiles')->nullOnDelete();
            $table->index(['player_profile_id', 'challenger_profile_id', 'status'], 'battles_profile_challenger_status_idx');
            $table->index(['winner_profile_id', 'loser_profile_id'], 'battles_winner_profile_loser_profile_idx');
        });

        Schema::table('tournament_players', function (Blueprint $table): void {
            $table->foreignId('player_profile_id')->nullable()->after('user_id')->constrained('player_profiles')->cascadeOnDelete();
            $table->unique(['tournament_id', 'player_profile_id'], 'tournament_players_tournament_profile_unique');
        });

        Schema::table('ranking_scores', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->change();
            $table->foreignId('player_profile_id')->nullable()->after('user_id')->constrained('player_profiles')->cascadeOnDelete();
            $table->unique(['leaderboard_id', 'player_profile_id'], 'ranking_scores_leaderboard_profile_unique');
            $table->index(['leaderboard_id', 'player_profile_id'], 'ranking_scores_leaderboard_profile_idx');
        });

        Schema::table('ranking_history', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->change();
            $table->foreignId('player_profile_id')->nullable()->after('user_id')->constrained('player_profiles')->cascadeOnDelete();
            $table->index(['source_type', 'source_id', 'player_profile_id'], 'ranking_history_source_profile_idx');
            $table->unique(
                ['leaderboard_id', 'source_type', 'source_id', 'player_profile_id'],
                'ranking_history_leaderboard_source_profile_unique'
            );
        });

        DB::table('player_profiles')->insertUsing(
            [
                'owner_user_id',
                'user_id',
                'child_profile_id',
                'kind',
                'blader_name',
                'first_name',
                'last_name',
                'gender',
                'birthday',
                'region_id',
                'province_id',
                'city_id',
                'profile_image_path',
                'created_at',
                'updated_at',
            ],
            DB::table('users')
                ->leftJoin('user_addresses', 'user_addresses.user_id', '=', 'users.id')
                ->selectRaw(
                    "users.id as owner_user_id,
                    users.id as user_id,
                    null as child_profile_id,
                    'account' as kind,
                    users.blader_name,
                    users.first_name,
                    users.last_name,
                    users.gender,
                    users.birthday,
                    user_addresses.region_id,
                    user_addresses.province_id,
                    user_addresses.city_id,
                    users.profile_image_path,
                    users.created_at,
                    users.updated_at"
                )
        );

        DB::table('player_profiles')->insertUsing(
            [
                'owner_user_id',
                'user_id',
                'child_profile_id',
                'kind',
                'blader_name',
                'first_name',
                'last_name',
                'gender',
                'birthday',
                'region_id',
                'province_id',
                'city_id',
                'profile_image_path',
                'created_at',
                'updated_at',
            ],
            DB::table('child_profiles')->selectRaw(
                "child_profiles.parent_user_id as owner_user_id,
                null as user_id,
                child_profiles.id as child_profile_id,
                'child' as kind,
                child_profiles.blader_name,
                child_profiles.first_name,
                child_profiles.last_name,
                child_profiles.gender,
                child_profiles.birthday,
                child_profiles.region_id,
                child_profiles.province_id,
                child_profiles.city_id,
                child_profiles.profile_image_path,
                child_profiles.created_at,
                child_profiles.updated_at"
            )
        );

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                'UPDATE battles b
                JOIN player_profiles target_profile ON target_profile.user_id = b.user_id
                JOIN player_profiles challenger_profile ON challenger_profile.user_id = b.challenger_id
                LEFT JOIN player_profiles winner_profile ON winner_profile.user_id = b.winner_user_id
                LEFT JOIN player_profiles loser_profile ON loser_profile.user_id = b.loser_user_id
                SET
                    b.player_profile_id = target_profile.id,
                    b.challenger_profile_id = challenger_profile.id,
                    b.winner_profile_id = winner_profile.id,
                    b.loser_profile_id = loser_profile.id'
            );

            DB::statement(
                'UPDATE tournament_players tp
                JOIN player_profiles pp ON pp.user_id = tp.user_id
                SET tp.player_profile_id = pp.id'
            );

            DB::statement(
                'UPDATE ranking_scores rs
                JOIN player_profiles pp ON pp.user_id = rs.user_id
                SET rs.player_profile_id = pp.id'
            );

            DB::statement(
                'UPDATE ranking_history rh
                JOIN player_profiles pp ON pp.user_id = rh.user_id
                SET rh.player_profile_id = pp.id'
            );

            return;
        }

        $profileIdsByUserId = DB::table('player_profiles')
            ->whereNotNull('user_id')
            ->pluck('id', 'user_id')
            ->mapWithKeys(fn ($profileId, $userId): array => [(int) $userId => (int) $profileId])
            ->all();

        DB::table('battles')
            ->select(['id', 'user_id', 'challenger_id', 'winner_user_id', 'loser_user_id'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($profileIdsByUserId): void {
                foreach ($rows as $row) {
                    DB::table('battles')
                        ->where('id', $row->id)
                        ->update([
                            'player_profile_id' => $profileIdsByUserId[(int) $row->user_id] ?? null,
                            'challenger_profile_id' => $profileIdsByUserId[(int) $row->challenger_id] ?? null,
                            'winner_profile_id' => $row->winner_user_id !== null
                                ? ($profileIdsByUserId[(int) $row->winner_user_id] ?? null)
                                : null,
                            'loser_profile_id' => $row->loser_user_id !== null
                                ? ($profileIdsByUserId[(int) $row->loser_user_id] ?? null)
                                : null,
                        ]);
                }
            });

        DB::table('tournament_players')
            ->select(['id', 'user_id'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($profileIdsByUserId): void {
                foreach ($rows as $row) {
                    DB::table('tournament_players')
                        ->where('id', $row->id)
                        ->update([
                            'player_profile_id' => $profileIdsByUserId[(int) $row->user_id] ?? null,
                        ]);
                }
            });

        DB::table('ranking_scores')
            ->select(['id', 'user_id'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($profileIdsByUserId): void {
                foreach ($rows as $row) {
                    DB::table('ranking_scores')
                        ->where('id', $row->id)
                        ->update([
                            'player_profile_id' => $profileIdsByUserId[(int) $row->user_id] ?? null,
                        ]);
                }
            });

        DB::table('ranking_history')
            ->select(['id', 'user_id'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($profileIdsByUserId): void {
                foreach ($rows as $row) {
                    DB::table('ranking_history')
                        ->where('id', $row->id)
                        ->update([
                            'player_profile_id' => $profileIdsByUserId[(int) $row->user_id] ?? null,
                        ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('ranking_history', function (Blueprint $table): void {
            $table->dropUnique('ranking_history_leaderboard_source_profile_unique');
            $table->dropIndex('ranking_history_source_profile_idx');
            $table->dropConstrainedForeignId('player_profile_id');
        });

        Schema::table('ranking_scores', function (Blueprint $table): void {
            $table->dropUnique('ranking_scores_leaderboard_profile_unique');
            $table->dropIndex('ranking_scores_leaderboard_profile_idx');
            $table->dropConstrainedForeignId('player_profile_id');
        });

        Schema::table('tournament_players', function (Blueprint $table): void {
            $table->dropUnique('tournament_players_tournament_profile_unique');
            $table->dropConstrainedForeignId('player_profile_id');
        });

        Schema::table('battles', function (Blueprint $table): void {
            $table->dropIndex('battles_profile_challenger_status_idx');
            $table->dropIndex('battles_winner_profile_loser_profile_idx');
            $table->dropConstrainedForeignId('player_profile_id');
            $table->dropConstrainedForeignId('challenger_profile_id');
            $table->dropConstrainedForeignId('winner_profile_id');
            $table->dropConstrainedForeignId('loser_profile_id');
        });

        Schema::dropIfExists('player_profiles');

        Schema::table('child_profiles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('region_id');
            $table->dropConstrainedForeignId('province_id');
            $table->dropConstrainedForeignId('city_id');
            $table->dropColumn('profile_image_path');
        });
    }
};
