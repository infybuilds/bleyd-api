<?php

namespace Tests\Feature\Api\V1;

use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminUserActivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('admin');

        return $admin;
    }

    public function test_admin_can_view_player_payments(): void
    {
        $player = User::factory()->create();
        $wallet = Wallet::query()->create(['user_id' => $player->id, 'balance_bz_minor' => 5000]);
        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $player->id,
            'actor_user_id' => $player->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOP_UP,
            'amount_bz_minor' => 5000,
            'balance_before_bz_minor' => 0,
            'balance_after_bz_minor' => 5000,
            'reference' => 'BLEYDPH-TESTTOPUP',
            'notes' => 'Top-up',
        ]);

        Sanctum::actingAs($this->admin());
        $this->getJson("/api/v1/admin/users/{$player->id}/payments")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.description', 'Wallet top-up');
    }

    public function test_admin_can_view_player_tournaments_and_empty_battles(): void
    {
        $organizer = User::factory()->create();
        $player = User::factory()->create();
        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Audit Cup',
            'status' => 'registration_open',
        ]);
        $profile = PlayerProfile::query()->create([
            'owner_user_id' => $player->id,
            'user_id' => $player->id,
            'kind' => 'account',
            'blader_name' => 'audit_player',
            'first_name' => 'Aud',
            'last_name' => 'It',
            'gender' => 'do_not_specify',
        ]);
        TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $player->id,
            'player_profile_id' => $profile->id,
            'status' => 'active',
        ]);

        Sanctum::actingAs($this->admin());

        $this->getJson("/api/v1/admin/users/{$player->id}/tournaments")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tournament_id', $tournament->id)
            ->assertJsonPath('data.0.tournament.title', 'Audit Cup');

        // No battles seeded -> empty paginated payload, not an error.
        $this->getJson("/api/v1/admin/users/{$player->id}/battles")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_non_admin_cannot_view_another_players_logs(): void
    {
        $player = User::factory()->create();
        $other = User::factory()->create();
        $other->assignRole('player');

        Sanctum::actingAs($other);
        $this->getJson("/api/v1/admin/users/{$player->id}/payments")->assertForbidden();
    }
}
