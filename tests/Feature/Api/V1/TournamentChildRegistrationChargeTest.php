<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildProfile;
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

class TournamentChildRegistrationChargeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * PRD-11-B: registering a child into a paid tournament charges based on ownership, not on
     * which profile is active. The parent (also the organizer here) adds their child via the
     * body while the active profile is the parent's own account — previously this skipped the
     * charge entirely (isSelfJoin=false); now it charges, logged as a net-zero self pair
     * (payer == organizer, PRD-15) rather than silently doing nothing.
     */
    public function test_registering_own_child_charges_regardless_of_active_profile(): void
    {
        $parent = User::factory()->create();
        Wallet::query()->create(['user_id' => $parent->id, 'balance_bz_minor' => 30000]);

        // Parent's own account profile is the active one.
        app(PlayerProfileSyncService::class)->ensureAccountProfileFor($parent);

        // Parent's child (a distinct blader profile owned by the parent).
        $child = ChildProfile::query()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => 'kiddo_blade',
            'first_name' => 'Kid',
            'last_name' => 'Do',
            'gender' => 'do_not_specify',
            'birthday' => '2015-01-01',
        ]);
        $childProfile = PlayerProfile::query()->create([
            'owner_user_id' => $parent->id,
            'user_id' => null,
            'child_profile_id' => $child->id,
            'kind' => 'child',
            'blader_name' => 'kiddo_blade',
            'first_name' => 'Kid',
            'last_name' => 'Do',
            'gender' => 'do_not_specify',
        ]);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $parent->id,
            'title' => 'Family Cup',
            'status' => 'registration_open',
        ]);
        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'paid',
            'fee_amount' => 50,
            'require_payment' => true,
        ]);

        Sanctum::actingAs($parent);

        // Register the CHILD (body user_id) while the active profile stays the parent account.
        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", [
            'user_id' => $childProfile->id,
        ]);

        $response->assertCreated();

        // The charge fired for the parent (ownership-based) and is logged. Parent is the
        // organizer, so it nets to zero — but it is recorded, not skipped.
        $rows = WalletTransaction::query()
            ->where('user_id', $parent->id)
            ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION)
            ->get();

        $this->assertCount(2, $rows, 'Ownership-based paid child join must be logged (net-zero pair), not skipped.');
        $this->assertSame(30000, (int) $parent->wallet()->first()->balance_bz_minor);
    }
}
