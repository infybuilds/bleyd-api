<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildProfile;
use App\Models\ParentRequest;
use App\Models\City;
use App\Models\Province;
use App\Models\Region;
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
        [$region, $province, $city] = $this->createLocationHierarchy();
        [$nextRegion, $nextProvince, $nextCity] = $this->createLocationHierarchy('North', 'North Province', 'North City');

        $parent = User::factory()->create(['blader_name' => 'parent-user']);
        $parent->assignRole(['player', 'parent']);

        Sanctum::actingAs($parent);

        $createResponse = $this->postJson('/api/v1/parent/children', [
            'blader_name' => 'kid-one',
            'first_name' => 'Kid',
            'last_name' => 'One',
            'gender' => 'female',
            'birthday' => '2015-06-21',
            'region_id' => $region->id,
            'province_id' => $province->id,
            'city_id' => $city->id,
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.blader_name', 'kid-one')
            ->assertJsonPath('data.first_name', 'Kid')
            ->assertJsonPath('data.birthday', '2015-06-21')
            ->assertJsonPath('data.address.region_id', $region->id)
            ->assertJsonPath('data.address.province_id', $province->id)
            ->assertJsonPath('data.address.city_id', $city->id);

        $childProfileId = (int) $createResponse->json('data.id');

        $this->getJson('/api/v1/parent/children')
            ->assertOk()
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('meta.limit', 1)
            ->assertJsonPath('meta.remaining', 0)
            ->assertJsonPath('data.0.id', $childProfileId);

        $this->getJson("/api/v1/parent/children/{$childProfileId}")
            ->assertOk()
            ->assertJsonPath('data.id', $childProfileId)
            ->assertJsonPath('data.blader_name', 'kid-one')
            ->assertJsonPath('data.address.city_id', $city->id);

        $this->patchJson("/api/v1/parent/children/{$childProfileId}", [
            'last_name' => 'Updated',
            'birthday' => '2015-06-22',
            'region_id' => $nextRegion->id,
            'province_id' => $nextProvince->id,
            'city_id' => $nextCity->id,
        ])->assertOk()
            ->assertJsonPath('data.last_name', 'Updated')
            ->assertJsonPath('data.birthday', '2015-06-22')
            ->assertJsonPath('data.address.city_id', $nextCity->id);

        $this->deleteJson("/api/v1/parent/children/{$childProfileId}")
            ->assertOk()
            ->assertJsonPath('message', 'Child profile removed.');

        $this->assertDatabaseMissing('child_profiles', [
            'id' => $childProfileId,
        ]);
    }

    public function test_parent_cannot_create_more_than_one_child_profile_by_default(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create(['blader_name' => 'capacity-parent']);
        $parent->assignRole(['player', 'parent']);

        ChildProfile::factory()->create([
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

    public function test_parent_can_create_second_child_profile_after_approved_additional_slot_request(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create(['blader_name' => 'approved-slots-parent']);
        $parent->assignRole(['player', 'parent']);

        ChildProfile::factory()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => 'existing-kid',
        ]);

        ParentRequest::query()->create([
            'requester_user_id' => $parent->id,
            'request_type' => ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT,
            'requested_additional_slots' => 1,
            'status' => ParentRequest::STATUS_APPROVED,
        ]);

        Sanctum::actingAs($parent);

        $this->postJson('/api/v1/parent/children', [
            'blader_name' => 'kid-two',
            'first_name' => 'Kid',
            'last_name' => 'Two',
            'gender' => 'male',
            'birthday' => '2014-02-12',
        ])->assertCreated()
            ->assertJsonPath('data.blader_name', 'kid-two');

        $this->getJson('/api/v1/parent/children')
            ->assertOk()
            ->assertJsonPath('meta.count', 2)
            ->assertJsonPath('meta.limit', 2)
            ->assertJsonPath('meta.remaining', 0);
    }

    public function test_parent_can_create_child_profile_without_location(): void
    {
        $this->seed(RbacSeeder::class);

        $parent = User::factory()->create(['blader_name' => 'no-location-parent']);
        $parent->assignRole(['player', 'parent']);

        Sanctum::actingAs($parent);

        $this->postJson('/api/v1/parent/children', [
            'blader_name' => 'kid-no-location',
            'first_name' => 'Kid',
            'last_name' => 'NoLocation',
            'gender' => 'male',
            'birthday' => '2014-02-12',
        ])->assertCreated()
            ->assertJsonPath('data.address.region_id', null)
            ->assertJsonPath('data.address.province_id', null)
            ->assertJsonPath('data.address.city_id', null);
    }

    public function test_parent_cannot_submit_partial_child_profile_location(): void
    {
        $this->seed(RbacSeeder::class);
        [$region, $province] = $this->createLocationHierarchyWithoutCity();

        $parent = User::factory()->create(['blader_name' => 'partial-location-parent']);
        $parent->assignRole(['player', 'parent']);

        Sanctum::actingAs($parent);

        $this->postJson('/api/v1/parent/children', [
            'blader_name' => 'kid-partial-location',
            'first_name' => 'Kid',
            'last_name' => 'Partial',
            'gender' => 'female',
            'birthday' => '2015-05-02',
            'region_id' => $region->id,
            'province_id' => $province->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['city_id']);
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

    /**
     * @return array{0: Region, 1: Province, 2: City}
     */
    private function createLocationHierarchy(
        string $regionName = 'Metro Manila',
        string $provinceName = 'Metro Manila',
        string $cityName = 'Quezon City',
    ): array {
        $region = Region::query()->create([
            'name' => $regionName,
        ]);

        $province = Province::query()->create([
            'region_id' => $region->id,
            'name' => $provinceName,
        ]);

        $city = City::query()->create([
            'region_id' => $region->id,
            'province_id' => $province->id,
            'name' => $cityName,
        ]);

        return [$region, $province, $city];
    }

    /**
     * @return array{0: Region, 1: Province}
     */
    private function createLocationHierarchyWithoutCity(): array
    {
        $region = Region::query()->create([
            'name' => 'South Region',
        ]);

        $province = Province::query()->create([
            'region_id' => $region->id,
            'name' => 'South Province',
        ]);

        return [$region, $province];
    }
}
