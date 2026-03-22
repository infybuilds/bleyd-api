<?php

namespace Tests\Feature\Api\V1;

use App\Models\OrganizerGrant;
use App\Models\TournamentRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizerRequestApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_player_can_submit_organizer_application(): void
    {
        $player = User::factory()->create();
        Role::findOrCreate('player', 'sanctum');
        $player->assignRole('player');
        Sanctum::actingAs($player);

        $response = $this->postJson('/api/v1/organizer-requests');

        $response->assertCreated()
            ->assertJsonPath('data.requester_user_id', $player->id)
            ->assertJsonPath('data.status', 'for_verification');

        $this->assertDatabaseHas('tournament_requests', [
            'requester_user_id' => $player->id,
            'status' => 'for_verification',
        ]);
    }

    public function test_player_cannot_submit_duplicate_pending_organizer_application(): void
    {
        $player = User::factory()->create();
        Sanctum::actingAs($player);

        TournamentRequest::query()->create([
            'requester_user_id' => $player->id,
            'status' => 'for_verification',
        ]);

        $response = $this->postJson('/api/v1/organizer-requests');

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_admin_can_list_and_review_organizer_applications(): void
    {
        $admin = User::factory()->create();
        $applicant = User::factory()->create();
        Role::findOrCreate('admin', 'sanctum');
        Role::findOrCreate('organizer', 'sanctum');
        $admin->assignRole('admin');

        $request = TournamentRequest::query()->create([
            'requester_user_id' => $applicant->id,
            'status' => 'for_verification',
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/organizer-requests?status=for_verification')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $request->id);

        $review = $this->patchJson("/api/v1/organizer-requests/{$request->id}", [
            'status' => 'approved',
        ]);

        $review->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('tournament_requests', [
            'id' => $request->id,
            'status' => 'approved',
        ]);
        $this->assertTrue($applicant->fresh()->hasRole('organizer'));
        $this->assertDatabaseHas('organizer_grants', [
            'user_id' => $applicant->id,
            'status' => 'active',
            'source_request_id' => $request->id,
        ]);

        $grant = OrganizerGrant::query()->where('user_id', $applicant->id)->first();
        $this->assertNotNull($grant?->valid_until);
    }

    public function test_admin_can_list_active_organizer_grants(): void
    {
        $admin = User::factory()->create();
        $activeOrganizer = User::factory()->create([
            'blader_name' => 'active-organizer',
            'email' => 'active-organizer@example.test',
        ]);
        $inactiveOrganizer = User::factory()->create([
            'blader_name' => 'inactive-organizer',
            'email' => 'inactive-organizer@example.test',
        ]);

        Role::findOrCreate('admin', 'sanctum');
        Role::findOrCreate('organizer', 'sanctum');
        $admin->assignRole('admin');
        $activeOrganizer->assignRole('organizer');
        $inactiveOrganizer->assignRole('organizer');

        OrganizerGrant::query()->create([
            'user_id' => $activeOrganizer->id,
            'status' => 'active',
            'valid_until' => now()->addDays(30)->toDateString(),
            'last_renewed_at' => now(),
        ]);

        OrganizerGrant::query()->create([
            'user_id' => $inactiveOrganizer->id,
            'status' => 'inactive',
            'valid_until' => now()->subDays(1)->toDateString(),
            'last_renewed_at' => now()->subDays(60),
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/organizer-grants?active_only=1&per_page=25')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $activeOrganizer->id)
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.is_active_now', true);
    }

    public function test_non_admin_cannot_review_organizer_applications(): void
    {
        $player = User::factory()->create();
        $request = TournamentRequest::query()->create([
            'requester_user_id' => $player->id,
            'status' => 'for_verification',
        ]);

        Sanctum::actingAs($player);

        $this->getJson('/api/v1/organizer-requests')
            ->assertForbidden();

        $this->patchJson("/api/v1/organizer-requests/{$request->id}", [
            'status' => 'declined',
        ])->assertForbidden();
    }

    public function test_player_can_cancel_own_pending_organizer_application(): void
    {
        $player = User::factory()->create();
        $request = TournamentRequest::query()->create([
            'requester_user_id' => $player->id,
            'status' => 'for_verification',
        ]);

        Sanctum::actingAs($player);

        $this->deleteJson("/api/v1/organizer-requests/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('tournament_requests', [
            'id' => $request->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_player_cannot_cancel_other_users_organizer_application(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $request = TournamentRequest::query()->create([
            'requester_user_id' => $owner->id,
            'status' => 'for_verification',
        ]);

        Sanctum::actingAs($other);

        $this->deleteJson("/api/v1/organizer-requests/{$request->id}")
            ->assertForbidden();
    }

    public function test_player_cannot_cancel_non_pending_organizer_application(): void
    {
        $player = User::factory()->create();
        $request = TournamentRequest::query()->create([
            'requester_user_id' => $player->id,
            'status' => 'approved',
            'expires_on' => now()->addDays(365)->toDateString(),
        ]);

        Sanctum::actingAs($player);

        $this->deleteJson("/api/v1/organizer-requests/{$request->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_admin_moderator_and_organizer_cannot_submit_organizer_application(): void
    {
        Role::findOrCreate('admin', 'sanctum');
        Role::findOrCreate('moderator', 'sanctum');
        Role::findOrCreate('organizer', 'sanctum');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/organizer-requests')->assertForbidden();

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');
        Sanctum::actingAs($moderator);
        $this->postJson('/api/v1/organizer-requests')->assertForbidden();

        $organizer = User::factory()->create();
        $organizer->assignRole('organizer');
        Sanctum::actingAs($organizer);
        $this->postJson('/api/v1/organizer-requests')->assertForbidden();
    }
}
