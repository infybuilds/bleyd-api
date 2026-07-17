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
 * PRD-28 (supersedes PRD-14 Option A): a player self-exits by REQUESTING withdrawal; the
 * organizer approves (removes + refunds via PRD-13) or declines. Instant self-delete is gone.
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

    public function test_requesting_withdrawal_does_not_remove_or_refund(): void
    {
        [$tournament, $player, $seat] = $this->chargedPendingSelfPlayer();

        Sanctum::actingAs($player);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request", [
            'reason' => 'Cannot attend anymore.',
        ])
            ->assertOk()
            ->assertJsonPath('data.withdrawal_status', 'requested');

        // Still registered, still charged — no refund yet.
        $this->assertDatabaseHas('tournament_players', [
            'id' => $seat->id,
            'withdrawal_status' => 'requested',
        ]);
        $this->assertSame(15000, (int) $player->wallet()->first()->balance_bz_minor);
        $this->assertDatabaseMissing('wallet_transactions', [
            'source_id' => $seat->id,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
        ]);
    }

    public function test_organizer_approval_removes_and_refunds(): void
    {
        [$tournament, $player, $seat] = $this->chargedPendingSelfPlayer();
        $organizer = User::query()->find($tournament->organizer_user_id);

        Sanctum::actingAs($player);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request")
            ->assertOk();

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request/approve")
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

    public function test_player_can_cancel_a_pending_withdrawal_request(): void
    {
        [$tournament, $player, $seat] = $this->chargedPendingSelfPlayer();

        Sanctum::actingAs($player);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request")->assertOk();
        $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request")
            ->assertOk()
            ->assertJsonPath('data.withdrawal_status', 'none');

        $this->assertDatabaseHas('tournament_players', ['id' => $seat->id, 'withdrawal_status' => 'none']);
    }

    public function test_organizer_can_decline_a_withdrawal_request(): void
    {
        [$tournament, $player, $seat] = $this->chargedPendingSelfPlayer();
        $organizer = User::query()->find($tournament->organizer_user_id);

        Sanctum::actingAs($player);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request")->assertOk();

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request/decline")
            ->assertOk()
            ->assertJsonPath('data.withdrawal_status', 'declined');

        // Player stays registered and charged.
        $this->assertDatabaseHas('tournament_players', ['id' => $seat->id, 'withdrawal_status' => 'declined']);
        $this->assertSame(15000, (int) $player->wallet()->first()->balance_bz_minor);
    }

    public function test_player_cannot_directly_delete_own_entry(): void
    {
        [$tournament, $player, $seat] = $this->chargedPendingSelfPlayer();

        Sanctum::actingAs($player);
        $this->deleteJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('tournament_players', ['id' => $seat->id]);
    }

    public function test_player_cannot_approve_their_own_withdrawal(): void
    {
        [$tournament, $player, $seat] = $this->chargedPendingSelfPlayer();

        Sanctum::actingAs($player);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request")->assertOk();
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request/approve")
            ->assertForbidden();

        $this->assertDatabaseHas('tournament_players', ['id' => $seat->id]);
    }

    public function test_checked_in_player_cannot_request_withdrawal(): void
    {
        [$tournament, $player, $seat] = $this->chargedPendingSelfPlayer();
        $seat->update(['checked_in_at' => now(), 'status' => 'active']);

        Sanctum::actingAs($player);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['checked_in_at']);

        $this->assertDatabaseHas('tournament_players', ['id' => $seat->id, 'withdrawal_status' => 'none']);
    }

    /**
     * PRD-45: in a tournament that does NOT require check-in, registration auto-stamps
     * checked_in_at for bracket bookkeeping. That artifact must not strand the player —
     * they can still request withdrawal before the tournament starts.
     */
    public function test_player_can_request_withdrawal_when_check_in_not_required_despite_auto_check_in(): void
    {
        $organizer = User::factory()->create();
        $player = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'No CheckIn Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);
        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'free',
            'require_payment' => false,
            'require_check_in' => false,
        ]);

        $profile = PlayerProfile::query()->create([
            'owner_user_id' => $player->id,
            'user_id' => $player->id,
            'kind' => 'account',
            'blader_name' => 'nocheckin',
            'first_name' => 'No',
            'last_name' => 'CheckIn',
            'gender' => 'do_not_specify',
        ]);

        // Auto-checked-in at registration because check-in is not required.
        $seat = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $player->id,
            'player_profile_id' => $profile->id,
            'status' => 'active',
            'checked_in_at' => now(),
        ]);

        Sanctum::actingAs($player);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/withdrawal-request")
            ->assertOk()
            ->assertJsonPath('data.withdrawal_status', 'requested');

        $this->assertDatabaseHas('tournament_players', ['id' => $seat->id, 'withdrawal_status' => 'requested']);
    }
}
