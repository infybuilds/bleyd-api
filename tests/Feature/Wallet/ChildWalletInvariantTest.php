<?php

namespace Tests\Feature\Wallet;

use App\Models\ChildProfile;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * PRD-10 guardrail: children share the parent's wallet; there is no independent child wallet,
 * and graduation yields a fresh, isolated wallet. These lock the invariants against regression.
 */
class ChildWalletInvariantTest extends TestCase
{
    use RefreshDatabase;

    public function test_wallets_are_user_scoped_with_no_child_association(): void
    {
        // I3: schema must never key a wallet on a child profile.
        $this->assertTrue(Schema::hasColumn('wallets', 'user_id'));
        $this->assertFalse(Schema::hasColumn('wallets', 'child_profile_id'));

        // No coupling helpers exist that would imply a child-owned wallet.
        $this->assertFalse(method_exists(Wallet::class, 'childProfile'));
        $this->assertFalse(method_exists(ChildProfile::class, 'wallet'));
    }

    public function test_wallet_for_is_user_scoped_and_idempotent(): void
    {
        $parent = User::factory()->create();
        $wallet = app(WalletService::class);

        $first = $wallet->walletFor($parent);
        $second = $wallet->walletFor($parent);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Wallet::query()->where('user_id', $parent->id)->count());
    }

    public function test_child_attributable_charge_resolves_to_parent_wallet_only(): void
    {
        // A child cannot transact; spend on a child's behalf is a charge on the parent User.
        $parent = User::factory()->create();
        $organizer = User::factory()->create();
        Wallet::query()->create(['user_id' => $parent->id, 'balance_bz_minor' => 10000]);
        Wallet::query()->create(['user_id' => $organizer->id, 'balance_bz_minor' => 0]);

        app(WalletService::class)->transferTournamentRegistrationFee(
            payer: $parent,
            recipient: $organizer,
            amountMinor: 5000,
        );

        $this->assertSame(5000, (int) $parent->wallet()->first()->balance_bz_minor);
        // Exactly the two User wallets exist — nothing child-scoped was created.
        $this->assertSame(2, Wallet::query()->count());
    }

    public function test_graduated_user_gets_a_fresh_isolated_wallet(): void
    {
        // I2: the parent has a funded wallet; a newly graduated user starts fresh and
        // shares no balance in either direction.
        $parent = User::factory()->create();
        Wallet::query()->create(['user_id' => $parent->id, 'balance_bz_minor' => 8000]);

        $graduated = User::factory()->create();
        $graduatedWallet = app(WalletService::class)->walletFor($graduated);

        $this->assertSame(0, (int) $graduatedWallet->balance_bz_minor);
        $this->assertNotSame(
            (int) $parent->wallet()->first()->id,
            (int) $graduatedWallet->id,
        );
        // Parent balance untouched by the new user's wallet creation.
        $this->assertSame(8000, (int) $parent->wallet()->first()->balance_bz_minor);
    }
}
