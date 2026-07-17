<?php

namespace Tests\Feature\Api\V1;

use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletTransactionTraceabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_transaction_exposes_payer_tournament_and_description(): void
    {
        $organizer = User::factory()->create(['blader_name' => 'org_boss']);
        $payer = User::factory()->create(['blader_name' => 'pay_er']);
        Wallet::query()->create(['user_id' => $payer->id, 'balance_bz_minor' => 10000]);
        Wallet::query()->create(['user_id' => $organizer->id, 'balance_bz_minor' => 0]);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Traceable Cup',
            'status' => 'registration_open',
        ]);

        $profile = PlayerProfile::query()->create([
            'owner_user_id' => $payer->id,
            'user_id' => $payer->id,
            'kind' => 'account',
            'blader_name' => 'pay_er',
            'first_name' => 'Pay',
            'last_name' => 'Er',
            'gender' => 'do_not_specify',
        ]);

        $seat = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $payer->id,
            'player_profile_id' => $profile->id,
            'status' => 'active',
        ]);

        app(WalletService::class)->transferTournamentRegistrationFee(
            payer: $payer,
            recipient: $organizer,
            amountMinor: 5000,
            sourceType: TournamentPlayer::class,
            sourceId: $seat->id,
        );

        // The organizer's credit row should trace back to the payer + tournament.
        Sanctum::actingAs($organizer);
        $response = $this->getJson('/api/v1/wallet/transactions');

        $response->assertOk()
            ->assertJsonPath('data.0.category', WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION)
            ->assertJsonPath('data.0.description', 'Registration fee for Traceable Cup')
            ->assertJsonPath('data.0.tournament.title', 'Traceable Cup')
            ->assertJsonPath('data.0.tournament.id', $tournament->id)
            ->assertJsonPath('data.0.actor_name', 'pay_er')
            ->assertJsonPath('data.0.counterparty_name', 'org_boss');

        $this->assertNotEmpty($response->json('data.0.reference'));
    }
}
