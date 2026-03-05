<?php

namespace Tests\Feature\Admin;

use App\Models\TournamentRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_overview_requires_admin_role(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);
        $this->getJson('/api/v1/admin/overview')->assertForbidden();
        $this->getJson('/api/v1/admin/organizer-grants')->assertForbidden();

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'users_total',
                    'tournaments_total',
                    'organizer_requests_pending',
                    'organizer_grants_active',
                ],
            ]);
        $this->getJson('/api/v1/admin/organizer-grants')
            ->assertOk()
            ->assertJsonStructure([
                'data',
                'links',
                'meta',
            ]);
    }

    public function test_organizer_request_admin_endpoints_require_admin_role(): void
    {
        $this->seed(RbacSeeder::class);

        $requester = User::factory()->create();
        $requester->assignRole('player');

        $request = TournamentRequest::query()->create([
            'requester_user_id' => (int) $requester->id,
            'status' => 'for_verification',
            'expires_on' => null,
        ]);

        $nonAdmin = User::factory()->create();
        $nonAdmin->assignRole('player');
        Sanctum::actingAs($nonAdmin);

        $this->getJson('/api/v1/organizer-requests')->assertForbidden();
        $this->patchJson("/api/v1/organizer-requests/{$request->id}", [
            'status' => 'approved',
        ])->assertForbidden();

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/organizer-requests')->assertOk();
        $this->patchJson("/api/v1/organizer-requests/{$request->id}", [
            'status' => 'declined',
        ])->assertOk();
    }
}
