<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use App\Models\Wallet;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminUserWalletBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_a_player_wallet_balance(): void
    {
        $this->seed(RbacSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $player = User::factory()->create();
        $player->assignRole('player');
        Wallet::query()->create(['user_id' => $player->id, 'balance_bz_minor' => 9_500]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/admin/users/{$player->id}/wallet")
            ->assertOk()
            ->assertJsonPath('data.balance_bz', '95.00')
            ->assertJsonPath('data.available_bz', '95.00')
            ->assertJsonPath('data.reserved_bz', '0.00');
    }

    public function test_non_admin_cannot_view_wallet_balance(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');

        $other = User::factory()->create();
        $other->assignRole('player');

        Sanctum::actingAs($other);

        $this->getJson("/api/v1/admin/users/{$player->id}/wallet")
            ->assertForbidden();
    }
}
