<?php

namespace Tests\Feature\Api\V1;

use App\Models\OrganizerGrant;
use App\Models\Wallet;
use App\Models\WalletSetting;
use App\Models\WalletTransaction;
use Database\Seeders\RbacSeeder;
use Tests\Feature\Tournament\TournamentFlowTestCase;

class TournamentCreationQuotaTest extends TournamentFlowTestCase
{
    /**
     * Pin the creation fee to 5 BZ so these quota assertions are deterministic regardless of the
     * configurable default (PRD-12).
     */
    private function pinCreationFeeToFiveBz(): void
    {
        WalletSetting::query()->updateOrCreate(
            ['key' => WalletSetting::TOURNAMENT_CREATION_FEE_BZ],
            ['value' => '5.00'],
        );
    }

    public function test_organizer_starts_with_five_free_tournament_creations(): void
    {
        $this->seed(RbacSeeder::class);
        $this->pinCreationFeeToFiveBz();

        $organizer = $this->createOrganizerWithGrant();
        $grant = OrganizerGrant::query()->where('user_id', $organizer->id)->firstOrFail();

        $this->assertSame(5, (int) $grant->free_tournament_creations_remaining);

        for ($remaining = 4; $remaining >= 0; $remaining--) {
            $this->createTournament($organizer, 'single_elimination');
            $grant->refresh();

            $this->assertSame($remaining, (int) $grant->free_tournament_creations_remaining);
        }

        // Free creations never charge the wallet...
        $wallet = Wallet::query()->where('user_id', $organizer->id)->firstOrFail();
        $this->assertSame(2000, (int) $wallet->balance_bz_minor);

        // ...but PRD-02 records each as a zero-amount `tournament_creation` audit row.
        $creationRows = WalletTransaction::query()
            ->where('user_id', $organizer->id)
            ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_CREATION);
        $this->assertSame(5, (clone $creationRows)->count());
        $this->assertSame(0, (int) $creationRows->sum('amount_bz_minor'));
    }

    public function test_sixth_tournament_costs_five_bz_after_free_quota_is_used(): void
    {
        $this->seed(RbacSeeder::class);
        $this->pinCreationFeeToFiveBz();

        $organizer = $this->createOrganizerWithGrant();
        $grant = OrganizerGrant::query()->where('user_id', $organizer->id)->firstOrFail();
        $wallet = Wallet::query()->where('user_id', $organizer->id)->firstOrFail();

        for ($i = 0; $i < 5; $i++) {
            $this->createTournament($organizer, 'single_elimination');
        }

        $this->createTournament($organizer, 'single_elimination');

        $grant->refresh();
        $wallet->refresh();

        $this->assertSame(0, (int) $grant->free_tournament_creations_remaining);
        $this->assertSame(1500, (int) $wallet->balance_bz_minor);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $organizer->id,
            'actor_user_id' => $organizer->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_CREATION,
            'amount_bz_minor' => 500,
            'balance_before_bz_minor' => 2000,
            'balance_after_bz_minor' => 1500,
        ]);
    }
}
