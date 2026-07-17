<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildProfile;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminParentDirectoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('admin');

        return $admin;
    }

    private function parentWithChild(string $bladerName): User
    {
        $parent = User::factory()->create(['blader_name' => $bladerName, 'email_verified_at' => now()]);
        $parent->assignRole('parent');

        ChildProfile::query()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => $bladerName.'_kid',
            'first_name' => 'Kid',
            'last_name' => 'One',
            'gender' => 'do_not_specify',
            'birthday' => '2015-01-01',
        ]);

        return $parent;
    }

    public function test_admin_can_list_parents_with_children(): void
    {
        $parent = $this->parentWithChild('mama_blade');
        // A non-parent must not appear in the directory.
        User::factory()->create()->assignRole('player');

        Sanctum::actingAs($this->admin());
        $response = $this->getJson('/api/v1/admin/parents');

        $response->assertOk()
            ->assertJsonPath('data.0.blader_name', 'mama_blade')
            ->assertJsonPath('data.0.children_count', 1)
            ->assertJsonPath('data.0.children.0.blader_name', 'mama_blade_kid')
            ->assertJsonCount(1, 'data');
    }

    public function test_search_matches_parent_blader_name(): void
    {
        $this->parentWithChild('alpha_parent');
        $this->parentWithChild('beta_parent');

        Sanctum::actingAs($this->admin());
        $response = $this->getJson('/api/v1/admin/parents?search=alpha');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.blader_name', 'alpha_parent');
    }

    public function test_non_admin_cannot_list_parents(): void
    {
        $parent = $this->parentWithChild('gamma_parent');

        Sanctum::actingAs($parent);
        $this->getJson('/api/v1/admin/parents')->assertForbidden();
    }

    public function test_directory_exposes_durable_id_review_urls_from_approved_request(): void
    {
        $parent = $this->parentWithChild('id_parent');
        $request = \App\Models\ParentRequest::query()->create([
            'requester_user_id' => $parent->id,
            'request_type' => \App\Models\ParentRequest::TYPE_PARENT_ACCESS,
            'status' => \App\Models\ParentRequest::STATUS_APPROVED,
            'id_front_image' => 'id-uploads/parent-requests/'.$parent->id.'/front.jpg',
            'id_back_image' => 'id-uploads/parent-requests/'.$parent->id.'/back.jpg',
        ]);

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/v1/admin/parents')
            ->assertOk()
            ->assertJsonPath('data.0.blader_name', 'id_parent')
            ->assertJsonPath('data.0.id_front_image_url', route('request-images.show', [
                'type' => 'parent',
                'requestId' => $request->id,
                'field' => 'id_front_image',
            ]))
            ->assertJsonPath('data.0.id_back_image_url', route('request-images.show', [
                'type' => 'parent',
                'requestId' => $request->id,
                'field' => 'id_back_image',
            ]));
    }

    public function test_directory_returns_null_id_urls_when_no_approved_request(): void
    {
        $this->parentWithChild('no_id_parent');

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/v1/admin/parents')
            ->assertOk()
            ->assertJsonPath('data.0.id_front_image_url', null)
            ->assertJsonPath('data.0.id_back_image_url', null);
    }
}
