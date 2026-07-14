<?php

namespace Tests\Feature\Api\V1;

use App\Models\ChildProfile;
use App\Models\OrganizerGrant;
use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\User;
use App\Services\Auth\ActivePlayerProfileResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * PRD-44: a child profile acting on behalf of a parent-organizer is a normal
 * player — it must not inherit organizer control (delete) of the parent's
 * tournaments.
 */
class ChildTournamentControlTest extends TestCase
{
    use RefreshDatabase;

    private function organizerParentWithChild(): array
    {
        Role::findOrCreate('organizer', 'sanctum');
        $parent = User::factory()->create();
        $parent->assignRole('organizer');
        OrganizerGrant::query()->create([
            'user_id' => $parent->id,
            'status' => 'active',
            'valid_until' => now()->addDays(365)->toDateString(),
            'last_renewed_at' => now(),
        ]);

        $child = ChildProfile::query()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => 'kiddo_blade',
            'first_name' => 'Kid',
            'last_name' => 'Do',
            'gender' => 'do_not_specify',
            'birthday' => '2015-01-01',
        ]);
        $childProfile = PlayerProfile::query()->create([
            'owner_user_id' => $parent->id,
            'user_id' => null,
            'child_profile_id' => $child->id,
            'kind' => 'child',
            'blader_name' => 'kiddo_blade',
            'first_name' => 'Kid',
            'last_name' => 'Do',
            'gender' => 'do_not_specify',
        ]);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $parent->id,
            'title' => 'Family Cup',
            'status' => 'draft',
        ]);

        return [$parent, $childProfile, $tournament];
    }

    public function test_owner_can_delete_but_child_profile_cannot(): void
    {
        [$parent, $childProfile, $tournament] = $this->organizerParentWithChild();

        Sanctum::actingAs($parent);

        // Account context (no active-child header): the organizer owner may delete.
        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.viewer_can_delete', true);

        // Acting as the child profile: delete is not exposed...
        $this->getJson("/api/v1/tournaments/{$tournament->id}", [
            ActivePlayerProfileResolver::HEADER_NAME => (string) $childProfile->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.viewer_can_delete', false);

        // ...and the destroy endpoint rejects the child-context request.
        $this->deleteJson("/api/v1/tournaments/{$tournament->id}", [], [
            ActivePlayerProfileResolver::HEADER_NAME => (string) $childProfile->id,
        ])->assertForbidden();

        $this->assertDatabaseHas('tournaments', ['id' => $tournament->id]);

        // The parent (account context) can still delete it.
        $this->deleteJson("/api/v1/tournaments/{$tournament->id}")->assertNoContent();
        $this->assertDatabaseMissing('tournaments', ['id' => $tournament->id]);
    }
}
