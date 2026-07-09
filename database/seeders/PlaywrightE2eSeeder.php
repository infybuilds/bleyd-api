<?php

namespace Database\Seeders;

use App\Models\Battle;
use App\Models\Tournament;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class PlaywrightE2eSeeder extends Seeder
{
    private const PLAYER_ONE_EMAIL = 'test.player01@bleyd.local';

    private const PLAYER_TWO_EMAIL = 'test.player02@bleyd.local';

    private const ORGANIZER_EMAIL = 'test.organizer01@bleyd.local';

    private const HISTORICAL_BATTLE_CODE = 'E2E-HIST-01';

    private const BROKEN_BANNER_SLUG = 'e2e-broken-banner';

    public function run(): void
    {
        $this->call([
            RbacSeeder::class,
            TestUsersSeeder::class,
            RankingSeeder::class,
        ]);

        $admin = User::query()->updateOrCreate(
            ['email' => 'test@example.com'],
            [
                'first_name' => 'Test',
                'last_name' => 'User',
                'gender' => 'do_not_specify',
                'blader_name' => 'test_user',
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ],
        );

        $admin->assignRole('admin');

        /** @var PlayerProfileSyncService $profileSync */
        $profileSync = app(PlayerProfileSyncService::class);

        /** @var User $playerOne */
        $playerOne = User::query()
            ->where('email', self::PLAYER_ONE_EMAIL)
            ->firstOrFail();

        /** @var User $playerTwo */
        $playerTwo = User::query()
            ->where('email', self::PLAYER_TWO_EMAIL)
            ->firstOrFail();

        /** @var User $organizer */
        $organizer = User::query()
            ->where('email', self::ORGANIZER_EMAIL)
            ->firstOrFail();

        $playerOneProfile = $profileSync->ensureAccountProfileFor($playerOne);
        $playerTwoProfile = $profileSync->ensureAccountProfileFor($playerTwo);

        Battle::query()->updateOrCreate(
            ['battle_code' => self::HISTORICAL_BATTLE_CODE],
            [
                'user_id' => $playerTwo->id,
                'player_profile_id' => $playerTwoProfile->id,
                'challenger_id' => $playerOne->id,
                'challenger_profile_id' => $playerOneProfile->id,
                'winner_user_id' => $playerOne->id,
                'winner_profile_id' => $playerOneProfile->id,
                'loser_user_id' => $playerTwo->id,
                'loser_profile_id' => $playerTwoProfile->id,
                'battle_code' => self::HISTORICAL_BATTLE_CODE,
                'status' => 'game_over',
                'mode' => 'beyblade_1v1',
                'started_at' => now()->subMinutes(20),
                'ended_at' => now()->subMinutes(16),
                'winner_validated' => true,
                'challenger_validated' => true,
                'result_conflict_count' => 0,
            ],
        );

        // Tournament whose banner path points at a file that does not exist, so
        // the banner <img> 404s. Exercises the PRD-08 onError placeholder fallback.
        Tournament::query()->updateOrCreate(
            ['slug' => self::BROKEN_BANNER_SLUG],
            [
                'organizer_user_id' => $organizer->id,
                'title' => 'E2E Broken Banner Cup',
                'status' => 'registration_open',
                'banner_path' => 'tournament-banners/e2e/does-not-exist.png',
            ],
        );
    }
}
