<?php

namespace Tests\Feature\Api\V1;

use App\Models\OrganizerGrant;
use App\Models\TournamentRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminOrganizerGrantIdReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    public function test_grant_exposes_durable_id_image_urls_from_source_request(): void
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('admin');

        $organizer = User::factory()->create();
        $request = TournamentRequest::query()->create([
            'requester_user_id' => $organizer->id,
            'status' => 'approved',
            'id_front_image' => 'id-uploads/organizer-requests/1/front.png',
            'id_back_image' => 'id-uploads/organizer-requests/1/back.png',
        ]);
        OrganizerGrant::query()->create([
            'user_id' => $organizer->id,
            'source_request_id' => $request->id,
            'status' => OrganizerGrant::STATUS_ACTIVE,
            'valid_until' => now()->addDays(200)->toDateString(),
            'last_renewed_at' => now(),
            'free_tournament_creations_remaining' => 0,
        ]);

        Sanctum::actingAs($admin);
        $response = $this->getJson('/api/v1/admin/organizer-grants');

        $response->assertOk();
        $this->assertStringContainsString(
            'request-images/organizer/'.$request->id.'/id_front_image',
            (string) $response->json('data.0.id_front_image_url'),
        );
        $this->assertStringContainsString(
            'request-images/organizer/'.$request->id.'/id_back_image',
            (string) $response->json('data.0.id_back_image_url'),
        );
    }
}
