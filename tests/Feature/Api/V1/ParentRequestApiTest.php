<?php

namespace Tests\Feature\Api\V1;

use App\Models\ParentRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ParentRequestApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_player_can_submit_parent_application(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');
        Sanctum::actingAs($player);

        $response = $this->postJson('/api/v1/parent-requests');

        $response->assertCreated()
            ->assertJsonPath('data.requester_user_id', $player->id)
            ->assertJsonPath('data.status', 'for_verification');

        $this->assertDatabaseHas('parent_requests', [
            'requester_user_id' => $player->id,
            'status' => 'for_verification',
        ]);
    }

    public function test_organizer_can_submit_parent_application(): void
    {
        $this->seed(RbacSeeder::class);

        $organizer = User::factory()->create();
        $organizer->assignRole(['player', 'organizer']);
        Sanctum::actingAs($organizer);

        $this->postJson('/api/v1/parent-requests')
            ->assertCreated()
            ->assertJsonPath('data.requester_user_id', $organizer->id)
            ->assertJsonPath('data.status', 'for_verification');
    }

    public function test_user_cannot_submit_duplicate_pending_parent_application(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');
        Sanctum::actingAs($player);

        ParentRequest::query()->create([
            'requester_user_id' => $player->id,
            'status' => 'for_verification',
        ]);

        $this->postJson('/api/v1/parent-requests')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_admin_and_moderator_can_list_and_review_parent_applications(): void
    {
        $this->seed(RbacSeeder::class);

        $applicant = User::factory()->create();
        $applicant->assignRole('player');

        $request = ParentRequest::query()->create([
            'requester_user_id' => $applicant->id,
            'status' => 'for_verification',
        ]);

        foreach (['admin', 'moderator'] as $reviewerRole) {
            $reviewer = User::factory()->create();
            $reviewer->assignRole($reviewerRole);

            Sanctum::actingAs($reviewer);

            $this->getJson('/api/v1/parent-requests?status=for_verification')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $request->id);

            $status = $reviewerRole === 'admin' ? 'approved' : 'declined';

            $response = $this->patchJson("/api/v1/parent-requests/{$request->id}", [
                'status' => $status,
            ]);

            $response->assertOk()
                ->assertJsonPath('data.status', $status)
                ->assertJsonPath('data.reviewed_by_user_id', $reviewer->id);

            $applicant->refresh();
            if ($status === 'approved') {
                $this->assertTrue($applicant->hasRole('player'));
                $this->assertTrue($applicant->hasRole('parent'));
            } else {
                $this->assertFalse($applicant->hasRole('parent'));
            }

            ParentRequest::query()->whereKey($request->id)->update([
                'status' => 'for_verification',
                'reviewed_by_user_id' => null,
                'reviewed_at' => null,
            ]);

            $applicant->syncRoles('player');
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_user_can_cancel_own_pending_parent_application(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');
        $request = ParentRequest::query()->create([
            'requester_user_id' => $player->id,
            'status' => 'for_verification',
        ]);

        Sanctum::actingAs($player);

        $this->deleteJson("/api/v1/parent-requests/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('parent_requests', [
            'id' => $request->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_user_cannot_cancel_other_users_parent_application(): void
    {
        $this->seed(RbacSeeder::class);

        $owner = User::factory()->create();
        $owner->assignRole('player');

        $other = User::factory()->create();
        $other->assignRole('player');

        $request = ParentRequest::query()->create([
            'requester_user_id' => $owner->id,
            'status' => 'for_verification',
        ]);

        Sanctum::actingAs($other);

        $this->deleteJson("/api/v1/parent-requests/{$request->id}")
            ->assertForbidden();
    }

    public function test_admin_moderator_and_existing_parent_cannot_submit_parent_application(): void
    {
        $this->seed(RbacSeeder::class);

        foreach (['admin', 'moderator', 'parent'] as $roleName) {
            $user = User::factory()->create();
            $user->assignRole($roleName);

            Sanctum::actingAs($user);

            $this->postJson('/api/v1/parent-requests')
                ->assertForbidden();

            $this->app['auth']->forgetGuards();
        }
    }
}
