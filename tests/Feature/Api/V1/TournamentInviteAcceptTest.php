<?php

namespace Tests\Feature\Api\V1;

use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentRegistration;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PRD-11-B invite: an organizer adds another user's profile to a paid tournament, creating a
 * pending invite with no charge; the invited user accepts (charging their own wallet, failing
 * loudly if unfunded) or declines (self-withdraw, nothing charged).
 */
class TournamentInviteAcceptTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Tournament, 1: User, 2: PlayerProfile, 3: User}
     */
    private function invitedScenario(int $inviteeBalance = 20000): array
    {
        $organizer = User::factory()->create();
        $invitee = User::factory()->create(['blader_name' => 'invitee_blade']);
        Wallet::query()->create(['user_id' => $invitee->id, 'balance_bz_minor' => $inviteeBalance]);
        Wallet::query()->create(['user_id' => $organizer->id, 'balance_bz_minor' => 0]);

        $inviteeProfile = app(PlayerProfileSyncService::class)->ensureAccountProfileFor($invitee);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Invite Cup',
            'status' => 'registration_open',
        ]);
        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'fee_amount' => 50,
            'require_payment' => true,
        ]);

        return [$tournament, $organizer, $inviteeProfile, $invitee];
    }

    private function organizerInvites(Tournament $tournament, User $organizer, PlayerProfile $inviteeProfile): int
    {
        Sanctum::actingAs($organizer);
        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [
            'user_id' => $inviteeProfile->id,
        ]);
        $response->assertCreated();

        return (int) $response->json('data.id');
    }

    public function test_organizer_invite_is_pending_and_uncharged_then_accept_charges(): void
    {
        [$tournament, $organizer, $inviteeProfile, $invitee] = $this->invitedScenario();

        $playerId = $this->organizerInvites($tournament, $organizer, $inviteeProfile);

        // Invite is pending, invitee not charged yet.
        $this->assertDatabaseHas('tournament_players', ['id' => $playerId, 'status' => 'pending']);
        $this->assertSame(20000, (int) $invitee->wallet()->first()->balance_bz_minor);
        $this->assertDatabaseCount('wallet_transactions', 0);

        // Invitee accepts -> charged + active.
        Sanctum::actingAs($invitee);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$playerId}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->assertSame(15000, (int) $invitee->wallet()->first()->balance_bz_minor);
        $this->assertSame(5000, (int) $organizer->wallet()->first()->balance_bz_minor);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $invitee->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 5000,
        ]);
    }

    public function test_only_the_invited_user_can_accept(): void
    {
        [$tournament, $organizer, $inviteeProfile] = $this->invitedScenario();
        $playerId = $this->organizerInvites($tournament, $organizer, $inviteeProfile);

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$playerId}/accept")
            ->assertForbidden();
    }

    public function test_accept_fails_loudly_when_invitee_cannot_pay(): void
    {
        [$tournament, $organizer, $inviteeProfile, $invitee] = $this->invitedScenario(inviteeBalance: 1000);
        $playerId = $this->organizerInvites($tournament, $organizer, $inviteeProfile);

        Sanctum::actingAs($invitee);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$playerId}/accept")
            ->assertUnprocessable();

        $this->assertSame(1000, (int) $invitee->wallet()->first()->balance_bz_minor);
        $this->assertDatabaseHas('tournament_players', ['id' => $playerId, 'status' => 'pending']);
    }

    public function test_invited_user_declines_via_withdrawal_request_then_approval_without_charge(): void
    {
        // PRD-28: self-exit (including declining an unpaid invite) routes through request → approval.
        // Nothing was charged, so approval simply removes the entry with no wallet movement.
        [$tournament, $organizer, $inviteeProfile, $invitee] = $this->invitedScenario();
        $playerId = $this->organizerInvites($tournament, $organizer, $inviteeProfile);

        Sanctum::actingAs($invitee);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$playerId}/withdrawal-request")
            ->assertOk()
            ->assertJsonPath('data.withdrawal_status', 'requested');

        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$playerId}/withdrawal-request/approve")
            ->assertNoContent();

        $this->assertDatabaseMissing('tournament_players', ['id' => $playerId]);
        $this->assertSame(20000, (int) $invitee->wallet()->first()->balance_bz_minor);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }
}
