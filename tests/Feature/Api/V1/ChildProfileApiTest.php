<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildProfile;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChildProfileApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_parent_can_create_list_show_update_and_delete_child_profiles(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create(['blader_name' => 'parent-user']);
        $parent->assignRole(['player', 'parent']);

        Sanctum::actingAs($parent);

        $createResponse = $this->postJson('/api/v1/parent/children', [
            'blader_name' => 'kid-one',
            'first_name' => 'Kid',
            'last_name' => 'One',
            'gender' => 'female',
            'birthday' => '2015-06-21',
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.blader_name', 'kid-one')
            ->assertJsonPath('data.first_name', 'Kid')
            ->assertJsonPath('data.birthday', '2015-06-21');

        $childProfileId = (int) $createResponse->json('data.id');

        $this->getJson('/api/v1/parent/children')
            ->assertOk()
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('meta.limit', 3)
            ->assertJsonPath('meta.remaining', 2)
            ->assertJsonPath('data.0.id', $childProfileId);

        $this->getJson("/api/v1/parent/children/{$childProfileId}")
            ->assertOk()
            ->assertJsonPath('data.id', $childProfileId)
            ->assertJsonPath('data.blader_name', 'kid-one');

        $this->patchJson("/api/v1/parent/children/{$childProfileId}", [
            'last_name' => 'Updated',
            'birthday' => '2015-06-22',
        ])->assertOk()
            ->assertJsonPath('data.last_name', 'Updated')
            ->assertJsonPath('data.birthday', '2015-06-22');

        $this->deleteJson("/api/v1/parent/children/{$childProfileId}")
            ->assertOk()
            ->assertJsonPath('message', 'Child profile removed.');

        $this->assertDatabaseMissing('child_profiles', [
            'id' => $childProfileId,
        ]);
    }

    public function test_parent_cannot_create_more_than_three_child_profiles(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create(['blader_name' => 'capacity-parent']);
        $parent->assignRole(['player', 'parent']);

        ChildProfile::factory()->count(3)->create([
            'parent_user_id' => $parent->id,
        ]);

        Sanctum::actingAs($parent);

        $this->postJson('/api/v1/parent/children', [
            'blader_name' => 'kid-four',
            'first_name' => 'Kid',
            'last_name' => 'Four',
            'gender' => 'male',
            'birthday' => '2014-02-12',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['children']);
    }

    public function test_parent_cannot_update_child_profile_blader_name(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create(['blader_name' => 'parent-user']);
        $parent->assignRole(['player', 'parent']);

        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => 'kid-one',
        ]);

        Sanctum::actingAs($parent);

        $this->patchJson("/api/v1/parent/children/{$childProfile->id}", [
            'blader_name' => 'kid-renamed',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['blader_name']);

        $this->assertDatabaseHas('child_profiles', [
            'id' => $childProfile->id,
            'blader_name' => 'kid-one',
        ]);
    }

    public function test_parent_cannot_create_child_profile_with_blader_name_taken_by_real_user(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create(['blader_name' => 'parent-user']);
        $parent->assignRole(['player', 'parent']);

        User::factory()->create(['blader_name' => 'taken-blader']);

        Sanctum::actingAs($parent);

        $this->postJson('/api/v1/parent/children', [
            'blader_name' => 'taken-blader',
            'first_name' => 'Kid',
            'last_name' => 'Taken',
            'gender' => 'female',
            'birthday' => '2016-01-01',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['blader_name']);
    }

    public function test_parent_cannot_create_child_profile_with_blader_name_taken_by_another_child_profile(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create(['blader_name' => 'parent-user']);
        $parent->assignRole(['player', 'parent']);

        ChildProfile::factory()->create([
            'blader_name' => 'shared-kid',
        ]);

        Sanctum::actingAs($parent);

        $this->postJson('/api/v1/parent/children', [
            'blader_name' => 'shared-kid',
            'first_name' => 'Kid',
            'last_name' => 'Taken',
            'gender' => 'female',
            'birthday' => '2016-01-01',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['blader_name']);
    }

    public function test_parent_cannot_access_another_parents_child_profile(): void
    {
        $this->seed(RbacSeeder::class);

        $owner = User::factory()->create(['blader_name' => 'owner-parent']);
        $owner->assignRole(['player', 'parent']);

        $otherParent = User::factory()->create(['blader_name' => 'other-parent']);
        $otherParent->assignRole(['player', 'parent']);

        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $owner->id,
        ]);

        Sanctum::actingAs($otherParent);

        $this->getJson("/api/v1/parent/children/{$childProfile->id}")
            ->assertNotFound();

        $this->patchJson("/api/v1/parent/children/{$childProfile->id}", [
            'first_name' => 'Intrusion',
        ])->assertNotFound();

        $this->deleteJson("/api/v1/parent/children/{$childProfile->id}")
            ->assertNotFound();
    }
}
