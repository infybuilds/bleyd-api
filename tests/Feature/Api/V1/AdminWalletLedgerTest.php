<?php

namespace Tests\Feature\Api\V1;

use App\Models\Tournament;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Wallet\WalletService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminWalletLedgerTest extends TestCase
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

    private function transactionFor(User $user, string $category, string $reference): void
    {
        $wallet = Wallet::query()->firstOrCreate(['user_id' => $user->id], ['balance_bz_minor' => 0]);
        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->id,
            'actor_user_id' => $user->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => $category,
            'amount_bz_minor' => 1000,
            'balance_before_bz_minor' => 0,
            'balance_after_bz_minor' => 1000,
            'reference' => $reference,
            'notes' => $category,
        ]);
    }

    public function test_admin_ledger_lists_all_users_and_filters_by_category(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $this->transactionFor($alice, WalletTransaction::CATEGORY_TOP_UP, 'BLEYDPH-A');
        $this->transactionFor($bob, WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION, 'BLEYDPH-B');

        Sanctum::actingAs($this->admin());

        $this->getJson('/api/v1/admin/wallet/transactions')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/admin/wallet/transactions?category='.WalletTransaction::CATEGORY_TOP_UP)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reference', 'BLEYDPH-A');
    }

    public function test_admin_ledger_can_be_filtered_by_player_name(): void
    {
        $alice = User::factory()->create(['blader_name' => 'AliceLedger']);
        $bob = User::factory()->create(['blader_name' => 'BobLedger']);
        $this->transactionFor($alice, WalletTransaction::CATEGORY_TOP_UP, 'BLEYDPH-ALICE');
        $this->transactionFor($bob, WalletTransaction::CATEGORY_TOP_UP, 'BLEYDPH-BOB');

        Sanctum::actingAs($this->admin());

        $this->getJson('/api/v1/admin/wallet/transactions?search=Alice')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reference', 'BLEYDPH-ALICE');
    }

    public function test_admin_ledger_can_be_filtered_by_date_range(): void
    {
        $user = User::factory()->create();
        $this->transactionFor($user, WalletTransaction::CATEGORY_TOP_UP, 'BLEYDPH-OLD');
        WalletTransaction::query()
            ->where('reference', 'BLEYDPH-OLD')
            ->update(['created_at' => now()->subYear()]);
        $this->transactionFor($user, WalletTransaction::CATEGORY_TOP_UP, 'BLEYDPH-NEW');

        Sanctum::actingAs($this->admin());

        $from = now()->startOfMonth()->toDateString();

        $this->getJson("/api/v1/admin/wallet/transactions?from={$from}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reference', 'BLEYDPH-NEW');
    }

    public function test_free_creation_is_logged_as_zero_amount_row(): void
    {
        $organizer = User::factory()->create();
        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Free Cup',
            'status' => 'draft',
        ]);

        app(WalletService::class)->recordFreeTournamentCreation(
            $organizer,
            Tournament::class,
            $tournament->id,
        );

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $organizer->id,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_CREATION,
            'amount_bz_minor' => 0,
            'balance_before_bz_minor' => 0,
            'balance_after_bz_minor' => 0,
            'notes' => 'Free creation credit used.',
        ]);
    }

    public function test_overview_reports_creation_and_registration_collected_totals(): void
    {
        $organizer = User::factory()->create();
        // Creation charge: a debit on the organizer.
        $wallet = Wallet::query()->firstOrCreate(['user_id' => $organizer->id], ['balance_bz_minor' => 0]);
        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $organizer->id,
            'actor_user_id' => $organizer->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_CREATION,
            'amount_bz_minor' => 4000,
            'balance_before_bz_minor' => 4000,
            'balance_after_bz_minor' => 0,
            'reference' => 'BLEYDPH-CREATE',
        ]);
        // Registration credited to the organizer.
        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $organizer->id,
            'actor_user_id' => $organizer->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 5000,
            'balance_before_bz_minor' => 0,
            'balance_after_bz_minor' => 5000,
            'reference' => 'BLEYDPH-REG',
        ]);

        Sanctum::actingAs($this->admin());

        $this->getJson('/api/v1/admin/wallet/overview')
            ->assertOk()
            ->assertJsonPath('data.tournament_creation_collected_bz', '40.00')
            ->assertJsonPath('data.tournament_registration_collected_bz', '50.00');
    }

    public function test_non_admin_cannot_read_ledger(): void
    {
        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);
        $this->getJson('/api/v1/admin/wallet/transactions')->assertForbidden();
    }
}
