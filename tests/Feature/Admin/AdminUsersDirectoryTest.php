<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\Admin\AdminUserSuspensionService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminUsersDirectoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    private function actingAsAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        return $admin;
    }

    public function test_directory_requires_admin_role(): void
    {
        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);
        $this->getJson('/api/v1/admin/users')->assertForbidden();
    }

    public function test_lists_all_users_including_players_without_ranking_scores(): void
    {
        $this->actingAsAdmin();

        $player = User::factory()->create(['blader_name' => 'solo_blader']);
        $player->assignRole('player');

        $this->getJson('/api/v1/admin/users')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'blader_name', 'email', 'role', 'is_suspended', 'created_at']],
                'links',
                'meta' => ['total', 'per_page', 'current_page'],
            ])
            ->assertJsonPath('meta.total', 2); // admin + player, no ranking data needed
    }

    public function test_search_matches_blader_name_email_and_exact_id(): void
    {
        $this->actingAsAdmin();

        $target = User::factory()->create([
            'blader_name' => 'find_me_blader',
            'email' => 'findme@example.com',
        ]);
        $target->assignRole('player');
        User::factory()->create(['blader_name' => 'someone_else'])->assignRole('player');

        $this->getJson('/api/v1/admin/users?search=find_me')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id);

        $this->getJson('/api/v1/admin/users?search=findme@example.com')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id);

        $this->getJson("/api/v1/admin/users?search={$target->id}")
            ->assertOk()
            ->assertJsonPath('data.0.id', $target->id);
    }

    public function test_role_filter_returns_only_that_role(): void
    {
        $this->actingAsAdmin();

        $organizer = User::factory()->create();
        $organizer->assignRole('organizer');
        User::factory()->create()->assignRole('player');

        $this->getJson('/api/v1/admin/users?role=organizer')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $organizer->id)
            ->assertJsonPath('data.0.role', 'organizer');
    }

    public function test_suspended_filter_isolates_suspended_users(): void
    {
        $admin = $this->actingAsAdmin();

        $suspended = User::factory()->create();
        $suspended->assignRole('player');
        app(AdminUserSuspensionService::class)->suspend($admin, $suspended, 'permanent', 'test');

        $active = User::factory()->create();
        $active->assignRole('player');

        $this->getJson('/api/v1/admin/users?suspended=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $suspended->id)
            ->assertJsonPath('data.0.is_suspended', true);

        $ids = collect($this->getJson('/api/v1/admin/users?suspended=0')->json('data'))
            ->pluck('id')
            ->all();
        $this->assertContains($active->id, $ids);
        $this->assertNotContains($suspended->id, $ids);
    }
}
