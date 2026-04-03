<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildProfile;
use App\Models\ParentRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
        Storage::fake('local');
        Storage::fake('public');

        $response = $this->postParentRequest();

        $response->assertCreated()
            ->assertJsonPath('data.requester_user_id', $player->id)
            ->assertJsonPath('data.request_type', ParentRequest::TYPE_PARENT_ACCESS)
            ->assertJsonPath('data.status', 'for_verification');

        $this->assertDatabaseHas('parent_requests', [
            'requester_user_id' => $player->id,
            'status' => 'for_verification',
        ]);

        $request = ParentRequest::query()
            ->where('requester_user_id', $player->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertNotNull($request->id_front_image);
        $this->assertNotNull($request->id_back_image);
        Storage::disk('local')->assertExists((string) $request->id_front_image);
        Storage::disk('local')->assertExists((string) $request->id_back_image);
        Storage::disk('public')->assertMissing((string) $request->id_front_image);
        Storage::disk('public')->assertMissing((string) $request->id_back_image);
    }

    public function test_player_can_submit_parent_application_without_back_image(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');
        Sanctum::actingAs($player);
        Storage::fake('local');

        $response = $this->postParentRequest([
            'id_back_image' => null,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.requester_user_id', $player->id)
            ->assertJsonPath('data.request_type', ParentRequest::TYPE_PARENT_ACCESS)
            ->assertJsonPath('data.status', 'for_verification')
            ->assertJsonPath('data.id_back_image', null);

        $request = ParentRequest::query()
            ->where('requester_user_id', $player->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertNotNull($request->id_front_image);
        $this->assertNull($request->id_back_image);
        Storage::disk('local')->assertExists((string) $request->id_front_image);
    }

    public function test_organizer_can_submit_parent_application(): void
    {
        $this->seed(RbacSeeder::class);

        $organizer = User::factory()->create();
        $organizer->assignRole(['player', 'organizer']);
        Sanctum::actingAs($organizer);

        $this->postParentRequest()
            ->assertCreated()
            ->assertJsonPath('data.requester_user_id', $organizer->id)
            ->assertJsonPath('data.request_type', ParentRequest::TYPE_PARENT_ACCESS)
            ->assertJsonPath('data.status', 'for_verification');
    }

    public function test_parent_can_submit_additional_child_slot_request_when_at_capacity(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create();
        $parent->assignRole(['player', 'parent']);
        ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
        ]);

        Sanctum::actingAs($parent);
        Storage::fake('local');

        $response = $this->postParentRequest([
            'request_type' => ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.request_type', ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT)
            ->assertJsonPath('data.requested_additional_slots', 1)
            ->assertJsonPath('data.status', ParentRequest::STATUS_FOR_VERIFICATION);

        $this->assertDatabaseHas('parent_requests', [
            'requester_user_id' => $parent->id,
            'request_type' => ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT,
            'requested_additional_slots' => 1,
            'status' => ParentRequest::STATUS_FOR_VERIFICATION,
        ]);
    }

    public function test_parent_cannot_submit_additional_child_slot_request_before_reaching_capacity(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create();
        $parent->assignRole(['player', 'parent']);

        Sanctum::actingAs($parent);

        $this->postParentRequest([
            'request_type' => ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['children']);
    }

    public function test_non_parent_cannot_submit_additional_child_slot_request(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);

        $this->postParentRequest([
            'request_type' => ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT,
        ])->assertForbidden();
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

        $this->postParentRequest()
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_user_cannot_submit_parent_application_without_front_image(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');
        Sanctum::actingAs($player);

        $this->postParentRequest([
            'id_front_image' => null,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id_front_image']);
    }

    public function test_user_cannot_submit_parent_application_with_non_image_file(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');
        Sanctum::actingAs($player);

        $this->postParentRequest([
            'id_back_image' => UploadedFile::fake()->create('id-back.pdf', 100, 'application/pdf'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id_back_image']);
    }

    public function test_user_cannot_submit_parent_application_with_oversized_image(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');
        Sanctum::actingAs($player);

        $this->postParentRequest([
            'id_front_image' => UploadedFile::fake()->image('id-front.jpg')->size(3000),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id_front_image']);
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
                ->assertJsonPath('data.request_type', ParentRequest::TYPE_PARENT_ACCESS)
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

    public function test_admin_can_review_additional_child_slot_request_without_assigning_roles(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create();
        $parent->assignRole(['player', 'parent']);

        $request = ParentRequest::query()->create([
            'requester_user_id' => $parent->id,
            'request_type' => ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT,
            'requested_additional_slots' => 1,
            'status' => ParentRequest::STATUS_FOR_VERIFICATION,
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/parent-requests/{$request->id}", [
            'status' => ParentRequest::STATUS_APPROVED,
        ])->assertOk()
            ->assertJsonPath('data.request_type', ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT)
            ->assertJsonPath('data.requested_additional_slots', 1)
            ->assertJsonPath('data.status', ParentRequest::STATUS_APPROVED);

        $parent->refresh();
        $this->assertTrue($parent->hasRole('parent'));
        $this->assertTrue($parent->hasRole('player'));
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

            $this->postParentRequest()
                ->assertForbidden();

            $this->app['auth']->forgetGuards();
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function postParentRequest(array $overrides = [])
    {
        return $this->post(
            '/api/v1/parent-requests',
            array_merge([
                'request_type' => ParentRequest::TYPE_PARENT_ACCESS,
                'id_front_image' => UploadedFile::fake()->image('id-front.jpg'),
                'id_back_image' => UploadedFile::fake()->image('id-back.jpg'),
            ], $overrides),
            ['Accept' => 'application/json'],
        );
    }
}
