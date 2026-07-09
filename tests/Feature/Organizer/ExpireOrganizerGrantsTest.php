<?php

namespace Tests\Feature\Organizer;

use App\Models\OrganizerGrant;
use App\Models\User;
use App\Services\Auth\ExpireOrganizerGrantsService;
use App\Services\Auth\UserCapabilitiesService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpireOrganizerGrantsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    /**
     * @return array{0: User, 1: OrganizerGrant}
     */
    private function organizerWithGrant(string $validUntil, string $status = OrganizerGrant::STATUS_ACTIVE): array
    {
        $user = User::factory()->create();
        $user->assignRole('organizer');

        $grant = OrganizerGrant::query()->create([
            'user_id' => $user->id,
            'status' => $status,
            'valid_until' => $validUntil,
            'last_renewed_at' => now(),
            'free_tournament_creations_remaining' => 0,
        ]);

        return [$user, $grant];
    }

    public function test_lapsed_grant_is_downgraded_and_role_removed(): void
    {
        [$user, $grant] = $this->organizerWithGrant(now()->subDay()->toDateString());

        $count = app(ExpireOrganizerGrantsService::class)->execute();

        $this->assertSame(1, $count);
        $this->assertSame(OrganizerGrant::STATUS_INACTIVE, $grant->fresh()->status);
        $this->assertFalse($user->fresh()->hasRole('organizer'));
    }

    public function test_current_grant_is_untouched(): void
    {
        [$user, $grant] = $this->organizerWithGrant(now()->addDays(30)->toDateString());

        $count = app(ExpireOrganizerGrantsService::class)->execute();

        $this->assertSame(0, $count);
        $this->assertSame(OrganizerGrant::STATUS_ACTIVE, $grant->fresh()->status);
        $this->assertTrue($user->fresh()->hasRole('organizer'));
    }

    public function test_command_downgrades_lapsed_grants(): void
    {
        [$user] = $this->organizerWithGrant(now()->subDay()->toDateString());

        $this->artisan('organizer-grants:expire')
            ->expectsOutputToContain('Downgraded 1')
            ->assertExitCode(0);

        $this->assertFalse($user->fresh()->hasRole('organizer'));
    }

    public function test_downgraded_organizer_may_reapply(): void
    {
        [$user] = $this->organizerWithGrant(now()->subDay()->toDateString());
        app(ExpireOrganizerGrantsService::class)->execute();

        $capabilities = app(UserCapabilitiesService::class);

        $this->assertTrue($capabilities->isOrganizerRequestRoleEligible($user->fresh()));
        $this->assertTrue($capabilities->canRequestOrganizer($user->fresh()));
    }

    public function test_active_organizer_may_not_reapply(): void
    {
        [$user] = $this->organizerWithGrant(now()->addDays(30)->toDateString());

        $this->assertFalse(
            app(UserCapabilitiesService::class)->isOrganizerRequestRoleEligible($user->fresh())
        );
    }
}
