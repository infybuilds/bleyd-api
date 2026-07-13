<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use App\Models\Wallet;
use App\Services\Auth\UserCapabilitiesService;
use App\Services\Wallet\WalletService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletSettingsConfigTest extends TestCase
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

    public function test_defaults_fall_back_to_config(): void
    {
        $wallet = app(WalletService::class);
        $this->assertSame(2500, $wallet->tournamentCreationFeeMinor());
        $this->assertSame(5000, $wallet->minimumWithdrawalBzMinor());
    }

    public function test_admin_can_configure_creation_fee_driving_charge_and_capability(): void
    {
        Sanctum::actingAs($this->admin());

        $this->patchJson('/api/v1/admin/wallet/settings', [
            'withdrawal_fee_rate_percent' => 0,
            'minimum_top_up_php' => 50,
            'tournament_creation_fee_bz' => 40,
        ])->assertOk()->assertJsonPath('data.tournament_creation_fee_bz', '40.00');

        $this->assertSame(4000, app(WalletService::class)->tournamentCreationFeeMinor());

        $organizer = User::factory()->create();
        $capabilities = app(UserCapabilitiesService::class)->toArray($organizer);
        $this->assertSame(40.0, $capabilities['tournament_creation_fee_bz']);
    }

    public function test_admin_can_configure_minimum_withdrawal_and_it_is_enforced(): void
    {
        Sanctum::actingAs($this->admin());
        $this->patchJson('/api/v1/admin/wallet/settings', [
            'withdrawal_fee_rate_percent' => 0,
            'minimum_top_up_php' => 50,
            'minimum_withdrawal_bz' => 100,
        ])->assertOk()->assertJsonPath('data.minimum_withdrawal_bz', '100.00');

        $player = User::factory()->create();
        Wallet::query()->create(['user_id' => $player->id, 'balance_bz_minor' => 30000]);
        $wallet = app(WalletService::class);

        $payload = [
            'amount_bz' => '50',
            'bank_name' => 'GCash',
            'account_name' => 'Player One',
            'account_number' => '09171234567',
        ];

        try {
            $wallet->createWithdrawal($player, $payload);
            $this->fail('Expected a validation exception for a below-minimum withdrawal.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount_bz', $exception->errors());
        }

        // At/above the minimum and within balance succeeds.
        $withdrawal = $wallet->createWithdrawal($player, array_merge($payload, ['amount_bz' => '150']));
        $this->assertSame(15000, (int) $withdrawal->amount_bz_minor);
    }

    public function test_non_admin_cannot_update_settings(): void
    {
        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);
        $this->patchJson('/api/v1/admin/wallet/settings', [
            'withdrawal_fee_rate_percent' => 0,
            'minimum_top_up_php' => 50,
        ])->assertForbidden();
    }
}
