<?php

namespace Tests\Feature\Services\Wallet;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WalletRegistrationTransferTest extends TestCase
{
    use RefreshDatabase;

    private function walletFor(User $user, int $balanceMinor): Wallet
    {
        return Wallet::query()->create([
            'user_id' => $user->id,
            'balance_bz_minor' => $balanceMinor,
        ]);
    }

    public function test_cross_account_transfer_debits_payer_and_credits_recipient(): void
    {
        $payer = User::factory()->create();
        $recipient = User::factory()->create();
        $this->walletFor($payer, 20000);
        $this->walletFor($recipient, 30000);

        app(WalletService::class)->transferTournamentRegistrationFee(
            payer: $payer,
            recipient: $recipient,
            amountMinor: 5000,
        );

        $this->assertSame(15000, (int) $payer->wallet()->first()->balance_bz_minor);
        $this->assertSame(35000, (int) $recipient->wallet()->first()->balance_bz_minor);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $payer->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 5000,
            'balance_before_bz_minor' => 20000,
            'balance_after_bz_minor' => 15000,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $recipient->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 5000,
            'balance_before_bz_minor' => 30000,
            'balance_after_bz_minor' => 35000,
        ]);
    }

    public function test_self_join_writes_paired_net_zero_ledger_rows(): void
    {
        // PRD-11 (root cause A) / PRD-15: an organizer joining their own paid tournament
        // (payer === recipient) must be logged, not silently skipped.
        $organizer = User::factory()->create();
        $this->walletFor($organizer, 30000);

        app(WalletService::class)->transferTournamentRegistrationFee(
            payer: $organizer,
            recipient: $organizer,
            amountMinor: 5000,
        );

        // Balance is unchanged (net zero) ...
        $this->assertSame(30000, (int) $organizer->wallet()->first()->balance_bz_minor);

        // ... but both legs are persisted for traceability.
        $rows = WalletTransaction::query()
            ->where('user_id', $organizer->id)
            ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION)
            ->get();

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing(
            [WalletTransaction::TYPE_DEBIT, WalletTransaction::TYPE_CREDIT],
            $rows->pluck('type')->all(),
        );

        foreach ($rows as $row) {
            $this->assertSame(5000, (int) $row->amount_bz_minor);
            // Each leg leaves the balance where it found it (net zero).
            $this->assertSame(
                (int) $row->balance_before_bz_minor,
                (int) $row->balance_after_bz_minor,
                'Self-join ledger rows must be net zero.',
            );
            $this->assertSame(30000, (int) $row->balance_after_bz_minor);
        }
    }

    public function test_transfer_throws_when_payer_balance_insufficient(): void
    {
        $payer = User::factory()->create();
        $recipient = User::factory()->create();
        $this->walletFor($payer, 1000);
        $this->walletFor($recipient, 0);

        $this->expectException(ValidationException::class);

        try {
            app(WalletService::class)->transferTournamentRegistrationFee(
                payer: $payer,
                recipient: $recipient,
                amountMinor: 5000,
            );
        } finally {
            // No partial movement or ledger rows on failure.
            $this->assertSame(1000, (int) $payer->wallet()->first()->balance_bz_minor);
            $this->assertDatabaseCount('wallet_transactions', 0);
        }
    }

    public function test_refund_restores_payer_and_claws_back_from_recipient(): void
    {
        // PRD-13: reversing a registration charge returns the fee to the player and
        // removes it from the organizer.
        $payer = User::factory()->create();
        $recipient = User::factory()->create();
        $this->walletFor($payer, 20000);
        $this->walletFor($recipient, 30000);

        $wallet = app(WalletService::class);
        $wallet->transferTournamentRegistrationFee(payer: $payer, recipient: $recipient, amountMinor: 5000);
        $wallet->refundTournamentRegistrationFee(originalPayer: $payer, originalRecipient: $recipient, amountMinor: 5000);

        // Balances are back where they started.
        $this->assertSame(20000, (int) $payer->wallet()->first()->balance_bz_minor);
        $this->assertSame(30000, (int) $recipient->wallet()->first()->balance_bz_minor);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $payer->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
            'amount_bz_minor' => 5000,
            'balance_before_bz_minor' => 15000,
            'balance_after_bz_minor' => 20000,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $recipient->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
            'amount_bz_minor' => 5000,
            'balance_before_bz_minor' => 35000,
            'balance_after_bz_minor' => 30000,
        ]);
    }

    public function test_self_join_refund_writes_paired_net_zero_rows(): void
    {
        $organizer = User::factory()->create();
        $this->walletFor($organizer, 30000);

        app(WalletService::class)->refundTournamentRegistrationFee(
            originalPayer: $organizer,
            originalRecipient: $organizer,
            amountMinor: 5000,
        );

        $this->assertSame(30000, (int) $organizer->wallet()->first()->balance_bz_minor);

        $rows = WalletTransaction::query()
            ->where('user_id', $organizer->id)
            ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND)
            ->get();

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing(
            [WalletTransaction::TYPE_DEBIT, WalletTransaction::TYPE_CREDIT],
            $rows->pluck('type')->all(),
        );
        foreach ($rows as $row) {
            $this->assertSame((int) $row->balance_before_bz_minor, (int) $row->balance_after_bz_minor);
            $this->assertSame(30000, (int) $row->balance_after_bz_minor);
        }
    }

    public function test_refund_throws_when_recipient_cannot_cover_clawback(): void
    {
        $payer = User::factory()->create();
        $recipient = User::factory()->create();
        $this->walletFor($payer, 15000);
        $this->walletFor($recipient, 1000);

        $this->expectException(ValidationException::class);

        try {
            app(WalletService::class)->refundTournamentRegistrationFee(
                originalPayer: $payer,
                originalRecipient: $recipient,
                amountMinor: 5000,
            );
        } finally {
            $this->assertSame(15000, (int) $payer->wallet()->first()->balance_bz_minor);
            $this->assertSame(1000, (int) $recipient->wallet()->first()->balance_bz_minor);
            $this->assertDatabaseCount('wallet_transactions', 0);
        }
    }
}
