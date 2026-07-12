<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletManualAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $admin;
    }

    private function playerWithBalance(int $minor): User
    {
        $player = User::factory()->create();
        $player->assignRole('player');
        Wallet::query()->create(['user_id' => $player->id, 'balance_bz_minor' => $minor]);

        return $player;
    }

    public function test_admin_can_credit_a_player_wallet(): void
    {
        $this->seed(RbacSeeder::class);
        $admin = $this->admin();
        $player = $this->playerWithBalance(10_000); // 100.00 BZ

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/admin/wallet/users/{$player->id}/adjust", [
            'direction' => 'credit',
            'amount_bz' => '25.50',
            'reason' => 'Promo credit for launch event.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'credit')
            ->assertJsonPath('data.category', 'manual_adjustment')
            ->assertJsonPath('data.amount_bz', '25.50');

        $this->assertSame(12_550, Wallet::query()->where('user_id', $player->id)->value('balance_bz_minor'));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $player->id,
            'actor_user_id' => $admin->id,
            'category' => WalletTransaction::CATEGORY_MANUAL_ADJUSTMENT,
            'type' => WalletTransaction::TYPE_CREDIT,
            'amount_bz_minor' => 2_550,
            'balance_before_bz_minor' => 10_000,
            'balance_after_bz_minor' => 12_550,
            'notes' => 'Promo credit for launch event.',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $admin->id,
            'action' => 'wallet.adjust',
            'subject_type' => (new User)->getMorphClass(),
            'subject_id' => $player->id,
        ]);
    }

    public function test_admin_can_debit_a_player_wallet(): void
    {
        $this->seed(RbacSeeder::class);
        $admin = $this->admin();
        $player = $this->playerWithBalance(10_000);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/admin/wallet/users/{$player->id}/adjust", [
            'direction' => 'debit',
            'amount_bz' => '40.00',
            'reason' => 'Reversing a support error.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'debit')
            ->assertJsonPath('data.amount_bz', '40.00');

        $this->assertSame(6_000, Wallet::query()->where('user_id', $player->id)->value('balance_bz_minor'));
    }

    public function test_debit_exceeding_balance_is_rejected_with_no_state_change(): void
    {
        $this->seed(RbacSeeder::class);
        $admin = $this->admin();
        $player = $this->playerWithBalance(3_000);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/admin/wallet/users/{$player->id}/adjust", [
            'direction' => 'debit',
            'amount_bz' => '50.00',
            'reason' => 'Should fail insufficient funds.',
        ])->assertStatus(422);

        $this->assertSame(3_000, Wallet::query()->where('user_id', $player->id)->value('balance_bz_minor'));
        $this->assertSame(0, WalletTransaction::query()->where('user_id', $player->id)->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'wallet.adjust')->count());
    }

    public function test_reason_is_required(): void
    {
        $this->seed(RbacSeeder::class);
        $admin = $this->admin();
        $player = $this->playerWithBalance(10_000);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/admin/wallet/users/{$player->id}/adjust", [
            'direction' => 'credit',
            'amount_bz' => '10.00',
        ])->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_non_admin_cannot_adjust_balances(): void
    {
        $this->seed(RbacSeeder::class);
        $player = $this->playerWithBalance(10_000);
        $other = User::factory()->create();
        $other->assignRole('player');

        Sanctum::actingAs($other);

        $this->postJson("/api/v1/admin/wallet/users/{$player->id}/adjust", [
            'direction' => 'credit',
            'amount_bz' => '10.00',
            'reason' => 'Not allowed.',
        ])->assertForbidden();

        $this->assertSame(10_000, Wallet::query()->where('user_id', $player->id)->value('balance_bz_minor'));
    }
}
