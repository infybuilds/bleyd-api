<?php

namespace Tests\Feature\Api\V1;

use App\Models\Tournament;
use App\Models\TournamentRegistration;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PRD-17: request -> approve -> charge. On an approval-gated paid tournament a self-join
 * creates a pending (requested) player with no charge; the organizer approves (charging the
 * fee) or declines.
 */
class TournamentApprovalFlowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Tournament, 1: User}
     */
    private function paidApprovalTournament(): array
    {
        $organizer = User::factory()->create();
        Wallet::query()->create(['user_id' => $organizer->id, 'balance_bz_minor' => 0]);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Approval Cup',
            'status' => 'registration_open',
        ]);
        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'fee_amount' => 50,
            'require_payment' => true,
            'require_approval' => true,
        ]);

        return [$tournament, $organizer];
    }

    private function fundedPlayer(int $balanceMinor = 20000): User
    {
        $player = User::factory()->create();
        Wallet::query()->create(['user_id' => $player->id, 'balance_bz_minor' => $balanceMinor]);

        return $player;
    }

    public function test_request_to_join_creates_pending_player_without_charging(): void
    {
        [$tournament] = $this->paidApprovalTournament();
        $player = $this->fundedPlayer();

        Sanctum::actingAs($player);
        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()->assertJsonPath('data.status', 'pending');

        // No charge yet.
        $this->assertSame(20000, (int) $player->wallet()->first()->balance_bz_minor);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_organizer_approval_charges_the_fee_and_activates(): void
    {
        [$tournament, $organizer] = $this->paidApprovalTournament();
        $player = $this->fundedPlayer();

        Sanctum::actingAs($player);
        $join = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);
        $playerId = (int) $join->json('data.id');

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$playerId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        // Charged on approval: player -50, organizer +50.
        $this->assertSame(15000, (int) $player->wallet()->first()->balance_bz_minor);
        $this->assertSame(5000, (int) $organizer->wallet()->first()->balance_bz_minor);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $player->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 5000,
        ]);
    }

    public function test_organizer_decline_denies_without_charging(): void
    {
        [$tournament, $organizer] = $this->paidApprovalTournament();
        $player = $this->fundedPlayer();

        Sanctum::actingAs($player);
        $playerId = (int) $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [])->json('data.id');

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$playerId}/decline")
            ->assertOk()
            ->assertJsonPath('data.status', 'denied');

        $this->assertSame(20000, (int) $player->wallet()->first()->balance_bz_minor);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_non_organizer_cannot_approve(): void
    {
        [$tournament] = $this->paidApprovalTournament();
        $player = $this->fundedPlayer();

        Sanctum::actingAs($player);
        $playerId = (int) $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [])->json('data.id');

        // The requesting player is not the organizer.
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$playerId}/approve")
            ->assertForbidden();
    }

    public function test_approval_fails_loudly_when_player_cannot_pay(): void
    {
        [$tournament, $organizer] = $this->paidApprovalTournament();
        $player = $this->fundedPlayer(balanceMinor: 1000); // below the 50 BZ fee

        Sanctum::actingAs($player);
        $playerId = (int) $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [])->json('data.id');

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$playerId}/approve")
            ->assertUnprocessable();

        // Player stays pending and uncharged.
        $this->assertSame(1000, (int) $player->wallet()->first()->balance_bz_minor);
        $this->assertDatabaseHas('tournament_players', ['id' => $playerId, 'status' => 'pending']);
    }
}
