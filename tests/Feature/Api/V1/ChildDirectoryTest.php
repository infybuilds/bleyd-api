<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildProfile;
use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChildDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $admin;
    }

    private function childFor(User $parent, string $name, bool $graduated = false): ChildProfile
    {
        return ChildProfile::query()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => $name,
            'first_name' => 'Kid',
            'last_name' => 'Do',
            'gender' => 'do_not_specify',
            'birthday' => '2015-01-01',
            'graduated_to_user_id' => $graduated ? $parent->id : null,
            'graduated_at' => $graduated ? now() : null,
        ]);
    }

    public function test_directory_includes_non_graduated_children_with_parent_reference(): void
    {
        $this->seed(RbacSeeder::class);
        $admin = $this->admin();
        $parent = User::factory()->create(['blader_name' => 'the_parent']);
        $this->childFor($parent, 'active_kid');
        $this->childFor($parent, 'grown_kid', graduated: true);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/admin/users?per_page=100')->assertOk();

        $rows = collect($response->json('data'));
        $child = $rows->firstWhere('blader_name', 'active_kid');

        $this->assertNotNull($child, 'Non-graduated child must appear in the directory.');
        $this->assertSame('child', $child['account_type']);
        $this->assertSame('the_parent', $child['parent']['blader_name']);
        $this->assertNull($child['email']);
        $this->assertNull($child['role']);

        $this->assertNull($rows->firstWhere('blader_name', 'grown_kid'), 'Graduated children must not appear as child rows.');
    }

    public function test_search_matches_child_blader_name(): void
    {
        $this->seed(RbacSeeder::class);
        $admin = $this->admin();
        $parent = User::factory()->create();
        $this->childFor($parent, 'zephyr_spark');

        Sanctum::actingAs($admin);

        $rows = collect($this->getJson('/api/v1/admin/users?search=zephyr')->assertOk()->json('data'));

        $this->assertTrue($rows->contains(fn ($r) => $r['blader_name'] === 'zephyr_spark' && $r['account_type'] === 'child'));
    }

    public function test_role_filter_excludes_children(): void
    {
        $this->seed(RbacSeeder::class);
        $admin = $this->admin();
        $parent = User::factory()->create();
        $parent->assignRole('player');
        $this->childFor($parent, 'hidden_kid');

        Sanctum::actingAs($admin);

        $rows = collect($this->getJson('/api/v1/admin/users?role=player&per_page=100')->assertOk()->json('data'));

        $this->assertTrue($rows->every(fn ($r) => $r['account_type'] === 'user'));
        $this->assertFalse($rows->contains(fn ($r) => $r['blader_name'] === 'hidden_kid'));
    }

    public function test_total_users_counts_non_graduated_children(): void
    {
        $this->seed(RbacSeeder::class);
        $admin = $this->admin();
        $userCount = User::query()->count();

        $parent = User::factory()->create();
        $this->childFor($parent, 'counted_kid');
        $this->childFor($parent, 'graduated_kid', graduated: true);

        Sanctum::actingAs($admin);

        // +1 for the new parent user, +1 for the single non-graduated child (graduated excluded).
        $this->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonPath('data.users_total', $userCount + 1 + 1);
    }

    public function test_child_payments_are_scoped_to_the_child_profile(): void
    {
        $this->seed(RbacSeeder::class);
        $admin = $this->admin();
        $parent = User::factory()->create();
        $wallet = Wallet::query()->create(['user_id' => $parent->id, 'balance_bz_minor' => 0]);
        $child = $this->childFor($parent, 'ledger_kid');
        $profile = PlayerProfile::query()->create([
            'owner_user_id' => $parent->id,
            'user_id' => null,
            'child_profile_id' => $child->id,
            'kind' => 'child',
            'blader_name' => 'ledger_kid',
            'first_name' => 'Kid',
            'last_name' => 'Do',
            'gender' => 'do_not_specify',
        ]);

        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $parent->id,
            'actor_user_id' => $parent->id,
            'player_profile_id' => $profile->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            'amount_bz_minor' => 5_000,
            'balance_before_bz_minor' => 0,
            'balance_after_bz_minor' => 0,
            'reference' => 'CHILD-LEDGER-1',
        ]);
        // A parent-only row must NOT surface under the child.
        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $parent->id,
            'actor_user_id' => $parent->id,
            'player_profile_id' => null,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOP_UP,
            'amount_bz_minor' => 5_000,
            'balance_before_bz_minor' => 0,
            'balance_after_bz_minor' => 5_000,
            'reference' => 'PARENT-ONLY-1',
        ]);

        Sanctum::actingAs($admin);

        $rows = collect($this->getJson("/api/v1/admin/children/{$child->id}/payments")->assertOk()->json('data'));

        $this->assertCount(1, $rows);
        $this->assertSame('CHILD-LEDGER-1', $rows->first()['reference']);
    }

    public function test_child_tournaments_are_scoped_to_the_child_profile(): void
    {
        $this->seed(RbacSeeder::class);
        $admin = $this->admin();
        $parent = User::factory()->create();
        $child = $this->childFor($parent, 'bracket_kid');
        $profile = PlayerProfile::query()->create([
            'owner_user_id' => $parent->id,
            'user_id' => null,
            'child_profile_id' => $child->id,
            'kind' => 'child',
            'blader_name' => 'bracket_kid',
            'first_name' => 'Kid',
            'last_name' => 'Do',
            'gender' => 'do_not_specify',
        ]);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $parent->id,
            'title' => 'Kids Cup',
            'status' => 'registration_open',
        ]);
        TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $parent->id,
            'player_profile_id' => $profile->id,
            'status' => 'active',
        ]);

        Sanctum::actingAs($admin);

        $rows = collect($this->getJson("/api/v1/admin/children/{$child->id}/tournaments")->assertOk()->json('data'));
        $this->assertCount(1, $rows);
    }

    public function test_non_admin_cannot_read_child_activity(): void
    {
        $this->seed(RbacSeeder::class);
        $parent = User::factory()->create();
        $child = $this->childFor($parent, 'blocked_kid');
        $other = User::factory()->create();
        $other->assignRole('player');

        Sanctum::actingAs($other);

        $this->getJson("/api/v1/admin/children/{$child->id}/payments")->assertForbidden();
    }
}
