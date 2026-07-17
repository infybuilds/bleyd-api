<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildProfile;
use App\Models\TournamentPlayer;
use App\Models\Tournament;
use App\Models\TournamentRegistration;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TournamentPlayerRegistrationParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_child_profile_can_self_join_open_tournament_using_active_profile_header(): void
    {
        $organizer = User::factory()->create();
        $parent = User::factory()->create();
        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
        ]);
        $childPlayerProfileId = $this->ensureChildProfileId($childProfile);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Child Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($parent);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $childPlayerProfileId)
            ->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $childPlayerProfileId)
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'user_id' => $parent->id,
            'player_profile_id' => $childPlayerProfileId,
            'status' => 'active',
        ]);
    }

    public function test_child_profile_self_join_stays_pending_when_check_in_is_required(): void
    {
        $organizer = User::factory()->create();
        $parent = User::factory()->create();
        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
        ]);
        $childPlayerProfileId = $this->ensureChildProfileId($childProfile);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Child Check-In Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => true,
            'check_in_admin_only' => false,
        ]);

        Sanctum::actingAs($parent);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $childPlayerProfileId)
            ->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $childPlayerProfileId)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'user_id' => $parent->id,
            'player_profile_id' => $childPlayerProfileId,
            'status' => 'pending',
        ]);
    }

    public function test_organizer_owner_can_self_join_their_own_open_tournament(): void
    {
        $organizer = User::factory()->create();
        $organizerProfileId = $this->ensureAccountProfileId($organizer);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Organizer Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $organizerProfileId)
            ->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $organizerProfileId)
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'user_id' => $organizer->id,
            'player_profile_id' => $organizerProfileId,
            'status' => 'active',
        ]);
    }

    public function test_organizer_owner_self_join_stays_pending_when_check_in_is_required(): void
    {
        $organizer = User::factory()->create();
        $organizerProfileId = $this->ensureAccountProfileId($organizer);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Organizer Check-In Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => true,
            'check_in_admin_only' => false,
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $organizerProfileId)
            ->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $organizerProfileId)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'user_id' => $organizer->id,
            'player_profile_id' => $organizerProfileId,
            'status' => 'pending',
        ]);
    }

    public function test_parent_account_and_child_profile_can_both_join_same_tournament(): void
    {
        $organizer = User::factory()->create();
        $parent = User::factory()->create();
        $accountProfileId = $this->ensureAccountProfileId($parent);
        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
        ]);
        $childPlayerProfileId = $this->ensureChildProfileId($childProfile);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Family Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => false,
        ]);

        TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $parent->id,
            'player_profile_id' => $accountProfileId,
            'status' => 'active',
        ]);

        Sanctum::actingAs($parent);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $childPlayerProfileId)
            ->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $childPlayerProfileId)
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'user_id' => $parent->id,
            'player_profile_id' => $childPlayerProfileId,
            'status' => 'active',
        ]);
    }

    public function test_legacy_profileless_account_row_is_reconciled_on_self_join(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();
        $joinerProfileId = $this->ensureAccountProfileId($joiner);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Legacy Account Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => false,
        ]);

        $legacyPlayer = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $joiner->id,
            'player_profile_id' => null,
            'status' => 'active',
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $joinerProfileId)
            ->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.id', $legacyPlayer->id)
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $joinerProfileId)
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('tournament_players', [
            'id' => $legacyPlayer->id,
            'tournament_id' => $tournament->id,
            'user_id' => $joiner->id,
            'player_profile_id' => $joinerProfileId,
            'status' => 'active',
        ]);

        $this->assertSame(1, TournamentPlayer::query()->where('tournament_id', $tournament->id)->count());
    }

    public function test_organizer_owner_reconciles_legacy_profileless_row_on_self_join(): void
    {
        $organizer = User::factory()->create();
        $organizerProfileId = $this->ensureAccountProfileId($organizer);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Legacy Organizer Join Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => false,
        ]);

        $legacyPlayer = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $organizer->id,
            'player_profile_id' => null,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $organizerProfileId)
            ->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.id', $legacyPlayer->id)
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $organizerProfileId)
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('tournament_players', [
            'id' => $legacyPlayer->id,
            'tournament_id' => $tournament->id,
            'user_id' => $organizer->id,
            'player_profile_id' => $organizerProfileId,
            'status' => 'active',
        ]);

        $this->assertSame(1, TournamentPlayer::query()->where('tournament_id', $tournament->id)->count());
    }

    public function test_self_join_is_blocked_for_manual_registration_tournaments(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();
        $joinerProfileId = $this->ensureAccountProfileId($joiner);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Manual Registration Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'manual',
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['registration_type']);

        $this->assertDatabaseMissing('tournament_players', [
            'tournament_id' => $tournament->id,
            'player_profile_id' => $joinerProfileId,
        ]);
    }

    public function test_organizer_can_add_players_in_manual_registration_tournaments(): void
    {
        $organizer = User::factory()->create();
        $targetUser = User::factory()->create();
        $targetProfileId = $this->ensureAccountProfileId($targetUser);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Organizer Manual Add Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'manual',
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($organizer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [
            'user_id' => $targetProfileId,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.tournament_id', $tournament->id)
            ->assertJsonPath('data.user_id', $targetProfileId)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'user_id' => $targetUser->id,
            'player_profile_id' => $targetProfileId,
            'status' => 'pending',
        ]);
    }

    public function test_join_is_blocked_when_tournament_reaches_max_players(): void
    {
        $organizer = User::factory()->create();
        $existingUser = User::factory()->create();
        $existingProfileId = $this->ensureAccountProfileId($existingUser);
        $joiner = User::factory()->create();
        $joinerProfileId = $this->ensureAccountProfileId($joiner);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Capacity Cup',
            'status' => 'registration_open',
            'max_players' => 1,
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => false,
        ]);

        TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $existingUser->id,
            'player_profile_id' => $existingProfileId,
            'status' => 'active',
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['max_players']);

        $this->assertDatabaseMissing('tournament_players', [
            'tournament_id' => $tournament->id,
            'player_profile_id' => $joinerProfileId,
        ]);
    }

    public function test_paid_self_join_deducts_fee_from_player_wallet_and_credits_organizer_wallet(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();
        $joinerProfileId = $this->ensureAccountProfileId($joiner);
        Wallet::query()->create([
            'user_id' => $organizer->id,
            'balance_bz_minor' => 0,
        ]);
        Wallet::query()->create([
            'user_id' => $joiner->id,
            'balance_bz_minor' => 1_000,
        ]);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Paid Registration Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'fee_amount' => 15,
            'require_payment' => true,
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $joinerProfileId)
            ->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertCreated()
            ->assertJsonPath('data.user_id', $joinerProfileId)
            ->assertJsonPath('data.status', 'active');

        $playerId = (int) $response->json('data.id');
        $transactionRefs = WalletTransaction::query()
            ->where('source_type', TournamentPlayer::class)
            ->where('source_id', $playerId)
            ->pluck('reference')
            ->all();

        $this->assertCount(2, $transactionRefs);
        $this->assertCount(2, array_unique($transactionRefs));

        $this->assertDatabaseHas('wallets', [
            'user_id' => $joiner->id,
            'balance_bz_minor' => 850,
        ]);

        $this->assertDatabaseHas('wallets', [
            'user_id' => $organizer->id,
            'balance_bz_minor' => 150,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $joiner->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 1500,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $organizer->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 1500,
        ]);

        $this->assertDatabaseHas('tournament_players', [
            'tournament_id' => $tournament->id,
            'player_profile_id' => $joinerProfileId,
            'status' => 'active',
        ]);
    }

    public function test_paid_self_join_fails_when_wallet_is_insufficient(): void
    {
        $organizer = User::factory()->create();
        $joiner = User::factory()->create();
        $joinerProfileId = $this->ensureAccountProfileId($joiner);
        Wallet::query()->create([
            'user_id' => $organizer->id,
            'balance_bz_minor' => 0,
        ]);
        Wallet::query()->create([
            'user_id' => $joiner->id,
            'balance_bz_minor' => 500,
        ]);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Paid Proof Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'fee_amount' => 15,
            'require_payment' => true,
            'require_check_in' => false,
        ]);

        Sanctum::actingAs($joiner);

        $response = $this->withHeader('X-Active-Player-Profile', (string) $joinerProfileId)
            ->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['wallet']);

        $this->assertDatabaseMissing('tournament_players', [
            'tournament_id' => $tournament->id,
            'player_profile_id' => $joinerProfileId,
        ]);
    }

    private function ensureAccountProfileId(User $user): int
    {
        return (int) app(PlayerProfileSyncService::class)
            ->ensureAccountProfileFor($user)
            ->id;
    }

    private function ensureChildProfileId(ChildProfile $childProfile): int
    {
        return (int) app(PlayerProfileSyncService::class)
            ->syncChildProfile($childProfile)
            ->id;
    }
}
