<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\OrganizerGrant;
use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentFormat;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\TournamentType;
use App\Models\User;
use App\Services\Auth\UserCapabilitiesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * PRD-36: admins + moderators supervise (view + manage) any tournament, EXCEPT the
 * money-moving owner-only actions (refund, paid-player removal, withdrawal approve/decline).
 */
class TournamentSupervisionTest extends TestCase
{
    use RefreshDatabase;

    private function createActiveOrganizer(): User
    {
        Role::findOrCreate('organizer', 'sanctum');
        $user = User::factory()->create();
        $user->assignRole('organizer');

        OrganizerGrant::query()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'valid_until' => now()->addDays(365)->toDateString(),
            'last_renewed_at' => now(),
        ]);

        return $user;
    }

    private function createSupervisor(string $role): User
    {
        Role::findOrCreate($role, 'sanctum');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function seatPendingPlayer(Tournament $tournament): TournamentPlayer
    {
        $player = User::factory()->create();
        $profile = PlayerProfile::query()->create([
            'owner_user_id' => $player->id,
            'user_id' => $player->id,
            'kind' => 'account',
            'blader_name' => 'pending_'.$player->id,
            'first_name' => 'Pending',
            'last_name' => 'Player',
            'gender' => 'do_not_specify',
        ]);

        return TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $player->id,
            'player_profile_id' => $profile->id,
            'status' => 'pending',
        ]);
    }

    private function makeTournament(User $organizer, string $status = 'registration_open'): Tournament
    {
        return Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Supervised Cup',
            'status' => $status,
        ]);
    }

    public function test_capabilities_expose_can_supervise_tournaments_for_admin_and_moderator(): void
    {
        $capabilities = app(UserCapabilitiesService::class);

        $admin = $this->createSupervisor('admin');
        $moderator = $this->createSupervisor('moderator');
        $organizer = $this->createActiveOrganizer();

        $this->assertTrue($capabilities->toArray($admin)['can_supervise_tournaments']);
        $this->assertTrue($capabilities->toArray($moderator)['can_supervise_tournaments']);
        $this->assertFalse($capabilities->toArray($organizer)['can_supervise_tournaments']);
    }

    public function test_supervising_admin_can_update_a_tournament_they_do_not_own_and_writes_an_audit_row(): void
    {
        $organizer = $this->createActiveOrganizer();
        $admin = $this->createSupervisor('admin');
        $tournament = $this->makeTournament($organizer, 'draft');

        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['title' => 'Renamed By Admin'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Renamed By Admin');

        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $admin->id,
            'action' => 'tournament.update',
            'subject_id' => $tournament->id,
        ]);
    }

    public function test_supervising_moderator_can_create_a_station_and_writes_an_audit_row(): void
    {
        $organizer = $this->createActiveOrganizer();
        $moderator = $this->createSupervisor('moderator');
        $tournament = $this->makeTournament($organizer);

        Sanctum::actingAs($moderator);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/stations", ['name' => 'Table A'])
            ->assertCreated();

        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $moderator->id,
            'action' => 'tournament.station_create',
            'subject_id' => $tournament->id,
        ]);
    }

    public function test_supervising_admin_can_approve_a_pending_join(): void
    {
        $organizer = $this->createActiveOrganizer();
        $admin = $this->createSupervisor('admin');
        $tournament = $this->makeTournament($organizer);
        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'free',
            'require_payment' => false,
        ]);
        $seat = $this->seatPendingPlayer($tournament);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/tournaments/{$tournament->id}/players/{$seat->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $admin->id,
            'action' => 'tournament.player_approve',
            'subject_id' => $tournament->id,
        ]);
    }

    public function test_non_owner_non_supervisor_still_gets_403_on_update(): void
    {
        $organizer = $this->createActiveOrganizer();
        $otherOrganizer = $this->createActiveOrganizer();
        $tournament = $this->makeTournament($organizer, 'draft');

        Sanctum::actingAs($otherOrganizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['title' => 'Hijacked'])
            ->assertForbidden();
    }

    public function test_owner_can_still_update_and_no_audit_row_is_written(): void
    {
        $organizer = $this->createActiveOrganizer();
        $tournament = $this->makeTournament($organizer, 'draft');

        Sanctum::actingAs($organizer);
        $this->patchJson("/api/v1/tournaments/{$tournament->id}", ['title' => 'Owner Rename'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Owner Rename');

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'tournament.update',
            'subject_id' => $tournament->id,
        ]);
    }

    public function test_admin_still_cannot_create_a_tournament(): void
    {
        $admin = $this->createSupervisor('admin');
        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);
        $type = TournamentType::query()->create(['name' => 'Official']);
        $format = TournamentFormat::query()->create(['name' => 'Swiss']);

        Sanctum::actingAs($admin);
        // draft skips publish-only banner/location rules so this asserts the role gate (403).
        $this->postJson('/api/v1/tournaments', [
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Admin Made',
            'status' => 'draft',
        ])->assertForbidden();
    }

    /**
     * The money-moving owner-only surface stays 403 for supervisors (PRD-36 first release).
     */
    #[DataProvider('ownerOnlyMoneyActions')]
    public function test_supervisor_is_forbidden_from_owner_only_money_actions(string $method, string $suffix): void
    {
        $organizer = $this->createActiveOrganizer();
        $admin = $this->createSupervisor('admin');
        $tournament = $this->makeTournament($organizer);
        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'fee_type' => 'free',
            'require_payment' => false,
        ]);
        $seat = $this->seatPendingPlayer($tournament);
        $seat->update(['status' => 'active']);

        Sanctum::actingAs($admin);
        $this->json($method, "/api/v1/tournaments/{$tournament->id}/players/{$seat->id}{$suffix}")
            ->assertForbidden();

        $this->assertDatabaseMissing('audit_logs', [
            'actor_user_id' => $admin->id,
            'subject_id' => $tournament->id,
        ]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function ownerOnlyMoneyActions(): array
    {
        return [
            'refund' => ['POST', '/refund'],
            'remove player' => ['DELETE', ''],
            'approve withdrawal' => ['POST', '/withdrawal-request/approve'],
            'decline withdrawal' => ['POST', '/withdrawal-request/decline'],
        ];
    }
}
