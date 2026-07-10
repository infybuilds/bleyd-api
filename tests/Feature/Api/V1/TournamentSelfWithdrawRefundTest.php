<?php

namespace Tests\Feature\Api\V1;

use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PRD-14 (Option A, Wave 0 decision): a player can directly self-withdraw before start and
 * before check-in, and a paid entry is auto-refunded (PRD-13).
 */
class TournamentSelfWithdrawRefundTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Tournament, 1: User, 2: TournamentPlayer}
     */
    private function chargedPendingSelfPlayer(): array
    {
        $organizer = User::factory()->create();
        $player = User::factory()->create();

        // Balances reflect a completed 50 BZ charge (player 200 -> 150, organizer +50).
        Wallet::query()->create(['user_id' => $player->id, 'balance_bz_minor' => 15000]);
        Wallet::query()->create(['user_id' => $organizer->id, 'balance_bz_minor' => 35000]);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Withdraw Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);
        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'fee_amount' => 50,
            'require_payment' => true,
            'require_check_in' => true, // pending + not checked-in => self-withdraw allowed
        ]);

        $profile = PlayerProfile::query()->create([
            'owner_user_id' => $player->id,
            'user_id' => $player->id,
            'kind' => 'account',
            'blader_name' => 'withdrawer',
            'first_name' => 'With',
            'last_name' => 'Drawer',
            'gender' => 'do_not_specify',
        ]);

        $seat = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $player->id,
            'player_profile_id' => $profile->id,
            'status' => 'pending',
            'checked_in_at' => null,
        ]);

        WalletTransaction::query()->create([
            'wallet_id' => Wallet::query()->where('user_id', $player->id)->value('id'),
            'user_id' => $player->id,
            'actor_user_id' => $player->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 5000,
            'balance_before_bz_minor' => 20000,
            'balance_after_bz_minor' => 15000,
            'source_type' => TournamentPlayer::class,
            'source_id' => $seat->id,
            'reference' => 'BLEYDPH-SELFWD'.$seat->id,
            'notes' => 'Tournament registration fee paid.',
        ]);

        return [$tournament, $player, $seat];
    }

    public function test_player_self_withdraw_auto_refunds_the_fee(): void
    {
        [$tournament, $player, $seat] = $this->chargedPendingSelfPlayer();
        $organizer = User::query()->find($tournament->organizer_user_id);

        Sanctum::actingAs($player);
        $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}")
            ->assertNoContent();

        // Removed and refunded to the player; clawed back from the organizer.
        $this->assertDatabaseMissing('tournament_players', ['id' => $seat->id]);
        $this->assertSame(20000, (int) $player->wallet()->first()->balance_bz_minor);
        $this->assertSame(30000, (int) $organizer->wallet()->first()->balance_bz_minor);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $player->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
            'amount_bz_minor' => 5000,
        ]);
    }

    public function test_checked_in_player_cannot_self_withdraw(): void
    {
        [$tournament, $player, $seat] = $this->chargedPendingSelfPlayer();
        $seat->update(['checked_in_at' => now(), 'status' => 'active']);

        Sanctum::actingAs($player);
        $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['checked_in_at']);

        // No refund, still registered.
        $this->assertDatabaseHas('tournament_players', ['id' => $seat->id]);
        $this->assertSame(15000, (int) $player->wallet()->first()->balance_bz_minor);
    }
}
