<?php

namespace Tests\Feature\Api\V1;

use App\Http\Resources\Api\V1\WalletTransactionResource;
use App\Models\ChildProfile;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletChildAttributionTest extends TestCase
{
    use RefreshDatabase;

    private function childProfileFor(User $parent, string $bladerName = 'kiddo_blade'): PlayerProfile
    {
        $child = ChildProfile::query()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => $bladerName,
            'first_name' => 'Kid',
            'last_name' => 'Do',
            'gender' => 'do_not_specify',
            'birthday' => '2015-01-01',
        ]);

        return PlayerProfile::query()->create([
            'owner_user_id' => $parent->id,
            'user_id' => null,
            'child_profile_id' => $child->id,
            'kind' => 'child',
            'blader_name' => $bladerName,
            'first_name' => 'Kid',
            'last_name' => 'Do',
            'gender' => 'do_not_specify',
        ]);
    }

    public function test_child_initiated_charge_records_the_profile_and_debits_the_parent(): void
    {
        $parent = User::factory()->create(['blader_name' => 'parent_main']);
        Wallet::query()->create(['user_id' => $parent->id, 'balance_bz_minor' => 20_000]);
        $organizer = User::factory()->create();

        $childProfile = $this->childProfileFor($parent);

        app(WalletService::class)->transferTournamentRegistrationFee(
            payer: $parent,
            recipient: $organizer,
            amountMinor: 5_000,
            sourceType: null,
            sourceId: null,
            notes: 'Tournament registration fee.',
            initiatingProfileId: $childProfile->id,
        );

        // Money still debits the PARENT wallet; the child never gets its own wallet (PRD-10) — only
        // the parent's and the organizer's wallets exist, none keyed on the child.
        $this->assertSame(15_000, (int) $parent->wallet()->first()->balance_bz_minor);
        $this->assertSame(2, Wallet::query()->count());
        $this->assertTrue(Wallet::query()->where('user_id', $parent->id)->exists());
        $this->assertTrue(Wallet::query()->where('user_id', $organizer->id)->exists());

        $debit = WalletTransaction::query()
            ->where('user_id', $parent->id)
            ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION)
            ->where('type', WalletTransaction::TYPE_DEBIT)
            ->firstOrFail();

        $this->assertSame($childProfile->id, (int) $debit->player_profile_id);
        $this->assertSame($parent->id, (int) $debit->actor_user_id, 'Ownership/actor stays the parent.');
    }

    public function test_resource_attributes_a_child_row_to_the_child_funded_by_the_parent(): void
    {
        $parent = User::factory()->create(['blader_name' => 'parent_main']);
        $wallet = Wallet::query()->create(['user_id' => $parent->id, 'balance_bz_minor' => 0]);
        $childProfile = $this->childProfileFor($parent, 'tiny_striker');

        $txn = WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $parent->id,
            'actor_user_id' => $parent->id,
            'player_profile_id' => $childProfile->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 5_000,
            'balance_before_bz_minor' => 0,
            'balance_after_bz_minor' => 0,
            'reference' => 'BLEYDPH-CHILDTEST',
        ]);

        $payload = (new WalletTransactionResource($txn->load(['playerProfile', 'actorUser'])))
            ->toArray(request());

        $this->assertSame('child', $payload['actor_kind']);
        $this->assertSame('tiny_striker', $payload['actor_name']);
        $this->assertSame('parent_main', $payload['funding_account_name']);
    }

    public function test_adult_initiated_row_attributes_to_the_user(): void
    {
        $user = User::factory()->create(['blader_name' => 'solo_blader']);
        $wallet = Wallet::query()->create(['user_id' => $user->id, 'balance_bz_minor' => 0]);

        $txn = WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->id,
            'actor_user_id' => $user->id,
            'player_profile_id' => null,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 5_000,
            'balance_before_bz_minor' => 0,
            'balance_after_bz_minor' => 0,
            'reference' => 'BLEYDPH-ADULTTEST',
        ]);

        $payload = (new WalletTransactionResource($txn->load(['playerProfile', 'actorUser'])))
            ->toArray(request());

        $this->assertSame('user', $payload['actor_kind']);
        $this->assertSame('solo_blader', $payload['actor_name']);
        $this->assertNull($payload['funding_account_name']);
    }

    public function test_attribution_survives_child_graduation(): void
    {
        $parent = User::factory()->create(['blader_name' => 'parent_main']);
        $wallet = Wallet::query()->create(['user_id' => $parent->id, 'balance_bz_minor' => 0]);
        $childProfile = $this->childProfileFor($parent, 'grows_up');

        $txn = WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $parent->id,
            'actor_user_id' => $parent->id,
            'player_profile_id' => $childProfile->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 5_000,
            'balance_before_bz_minor' => 0,
            'balance_after_bz_minor' => 0,
            'reference' => 'BLEYDPH-GRADTEST',
        ]);

        // Simulate graduation: the profile row is mutated in place (kind flips, child link cleared),
        // but blader_name is preserved. The FK on the transaction still points at the same row.
        $childProfile->forceFill(['kind' => 'account', 'child_profile_id' => null])->save();

        $payload = (new WalletTransactionResource($txn->fresh()->load(['playerProfile', 'actorUser'])))
            ->toArray(request());

        $this->assertSame('child', $payload['actor_kind'], 'Attribution reads the recorded FK, not live kind.');
        $this->assertSame('grows_up', $payload['actor_name']);
        $this->assertSame('parent_main', $payload['funding_account_name']);
    }
}
