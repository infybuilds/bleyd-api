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

class TournamentPlayerRefundTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Tournament, 1: User, 2: TournamentPlayer}
     */
    private function seatChargedPlayer(bool $paid = true): array
    {
        $organizer = User::factory()->create();
        $player = User::factory()->create();

        // Balances reflect a completed 50 BZ charge: player 200 -> 150, organizer 300 -> 350.
        Wallet::query()->create(['user_id' => $player->id, 'balance_bz_minor' => 15000]);
        Wallet::query()->create(['user_id' => $organizer->id, 'balance_bz_minor' => 35000]);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Refund Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => $paid ? 'paid' : 'free',
            'fee_amount' => $paid ? 50 : null,
            'require_payment' => $paid,
        ]);

        $profile = PlayerProfile::query()->create([
            'owner_user_id' => $player->id,
            'user_id' => $player->id,
            'kind' => 'account',
            'blader_name' => 'refund_player_'.$player->id,
            'first_name' => 'Refund',
            'last_name' => 'Player',
            'gender' => 'do_not_specify',
        ]);

        $seat = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $player->id,
            'player_profile_id' => $profile->id,
            'status' => 'active',
        ]);

        if ($paid) {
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
                'reference' => 'BLEYDPH-TESTDEBIT'.$seat->id,
                'notes' => 'Tournament registration fee paid.',
            ]);
        }

        return [$tournament, $player, $seat];
    }

    public function test_removing_a_charged_player_auto_refunds_the_fee(): void
    {
        [$tournament, $player, $seat] = $this->seatChargedPlayer();
        $organizer = User::query()->find($tournament->organizer_user_id);

        Sanctum::actingAs($organizer);
        $response = $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}");

        $response->assertNoContent();

        // Fee returned to the player and clawed back from the organizer.
        $this->assertSame(20000, (int) Wallet::query()->where('user_id', $player->id)->value('balance_bz_minor'));
        $this->assertSame(30000, (int) Wallet::query()->where('user_id', $organizer->id)->value('balance_bz_minor'));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $player->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
            'amount_bz_minor' => 5000,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $organizer->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
            'amount_bz_minor' => 5000,
        ]);
        $this->assertDatabaseMissing('tournament_players', ['id' => $seat->id]);
    }

    public function test_removing_an_uncharged_player_does_not_refund(): void
    {
        [$tournament, $player, $seat] = $this->seatChargedPlayer(paid: false);
        $organizer = User::query()->find($tournament->organizer_user_id);

        Sanctum::actingAs($organizer);
        $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}")->assertNoContent();

        // No charge existed, so balances are untouched and no refund rows are written.
        $this->assertSame(15000, (int) Wallet::query()->where('user_id', $player->id)->value('balance_bz_minor'));
        $this->assertSame(35000, (int) Wallet::query()->where('user_id', $organizer->id)->value('balance_bz_minor'));
        $this->assertDatabaseMissing('wallet_transactions', [
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
        ]);
        $this->assertDatabaseMissing('tournament_players', ['id' => $seat->id]);
    }

    public function test_organizer_refunds_a_blader_who_stays_registered(): void
    {
        // PRD-34: refund the fee but keep the entry (status/seed unchanged).
        [$tournament, $player, $seat] = $this->seatChargedPlayer();
        $organizer = User::query()->find($tournament->organizer_user_id);

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/refund")
            ->assertOk()
            ->assertJsonPath('data.id', $seat->id)
            ->assertJsonPath('data.is_registration_refunded', true);

        // Refunded to the player, clawed back from the organizer — and STILL registered.
        $this->assertSame(20000, (int) Wallet::query()->where('user_id', $player->id)->value('balance_bz_minor'));
        $this->assertSame(30000, (int) Wallet::query()->where('user_id', $organizer->id)->value('balance_bz_minor'));
        $this->assertDatabaseHas('tournament_players', ['id' => $seat->id]);
        $this->assertDatabaseHas('wallet_transactions', [
            'source_id' => $seat->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
            'amount_bz_minor' => 5000,
        ]);
    }

    public function test_organizer_cannot_refund_a_paid_registration_after_tournament_start_or_completion(): void
    {
        [$tournament, $player, $seat] = $this->seatChargedPlayer();
        $organizer = User::query()->find($tournament->organizer_user_id);
        Sanctum::actingAs($organizer);

        foreach (['ongoing', 'completed'] as $status) {
            $tournament->update(['status' => $status]);

            $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/refund")
                ->assertUnprocessable()
                ->assertJsonValidationErrors('status');

            $this->assertSame(15000, (int) Wallet::query()->where('user_id', $player->id)->value('balance_bz_minor'));
            $this->assertSame(35000, (int) Wallet::query()->where('user_id', $organizer->id)->value('balance_bz_minor'));
            $this->assertDatabaseHas('tournament_players', ['id' => $seat->id]);
            $this->assertDatabaseMissing('wallet_transactions', [
                'source_id' => $seat->id,
                'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
            ]);
        }
    }

    public function test_refund_is_idempotent_and_does_not_double_credit(): void
    {
        [$tournament, $player, $seat] = $this->seatChargedPlayer();
        $organizer = User::query()->find($tournament->organizer_user_id);

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/refund")->assertOk();
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/refund")->assertOk();

        // Only one refund; the second is a no-op.
        $this->assertSame(20000, (int) Wallet::query()->where('user_id', $player->id)->value('balance_bz_minor'));
        $this->assertSame(1, WalletTransaction::query()
            ->where('source_id', $seat->id)
            ->where('type', WalletTransaction::TYPE_CREDIT)
            ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND)
            ->count());
    }

    public function test_non_organizer_cannot_refund_a_blader(): void
    {
        [$tournament, $player, $seat] = $this->seatChargedPlayer();

        Sanctum::actingAs($player);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/refund")
            ->assertForbidden();

        $this->assertSame(15000, (int) Wallet::query()->where('user_id', $player->id)->value('balance_bz_minor'));
    }
}
