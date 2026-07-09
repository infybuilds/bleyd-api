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
}
