<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RbacIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_rbac_seeder_creates_baseline_roles_and_permissions_for_sanctum_guard(): void
    {
        $this->seed(RbacSeeder::class);

        $this->assertDatabaseHas('roles', [
            'name' => 'admin',
            'guard_name' => 'sanctum',
        ]);

        $this->assertDatabaseHas('roles', [
            'name' => 'organizer',
            'guard_name' => 'sanctum',
        ]);

        $this->assertDatabaseHas('permissions', [
            'name' => 'organizer.approve',
            'guard_name' => 'sanctum',
        ]);

        $admin = Role::findByName('admin', 'sanctum');
        $organizer = Role::findByName('organizer', 'sanctum');
        $approvalPermission = Permission::findByName('organizer.approve', 'sanctum');
        $createTournamentPermission = Permission::findByName('tournament.create', 'sanctum');

        $this->assertTrue($admin->hasPermissionTo($approvalPermission));
        $this->assertTrue($organizer->hasPermissionTo($createTournamentPermission));
    }

    public function test_role_middleware_alias_works_with_sanctum_guard(): void
    {
        $this->seed(RbacSeeder::class);

        Route::middleware(['auth:sanctum', 'role:moderator,sanctum'])
            ->get('/api/v1/__rbac-role-check', static fn () => response()->json(['ok' => true]));

        $noRoleUser = User::factory()->create();
        Sanctum::actingAs($noRoleUser);

        $this->getJson('/api/v1/__rbac-role-check')->assertForbidden();

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');
        Sanctum::actingAs($moderator);

        $this->getJson('/api/v1/__rbac-role-check')
            ->assertOk()
            ->assertJsonPath('ok', true);
    }
}
