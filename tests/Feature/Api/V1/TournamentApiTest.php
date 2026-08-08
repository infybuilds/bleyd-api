<?php

namespace Tests\Feature\Api\V1;

use App\Models\OrganizerGrant;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentDoubleStageSetting;
use App\Models\TournamentFormat;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\TournamentRoundRobinSetting;
use App\Models\TournamentSwissSetting;
use App\Models\TournamentType;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TournamentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_tournament_index_defaults_to_upcoming_scope(): void
    {
        $organizer = User::factory()->create();

        $upcomingFuture = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Upcoming Future Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(2),
        ]);

        $upcomingWithoutDate = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Upcoming No Date Cup',
            'status' => 'draft',
            'starts_at' => null,
        ]);

        $startedButNotHistorical = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Started Cup',
            'status' => 'registration_open',
            'starts_at' => now()->subHour(),
        ]);

        $completed = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Completed Cup',
            'status' => 'completed',
            'starts_at' => now()->subDay(),
        ]);

        $response = $this->getJson('/api/v1/tournaments?per_page=100');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id);

        $this->assertTrue($ids->contains((int) $upcomingFuture->id));
        $this->assertTrue($ids->contains((int) $upcomingWithoutDate->id));
        $this->assertFalse($ids->contains((int) $startedButNotHistorical->id));
        $this->assertFalse($ids->contains((int) $completed->id));
    }

    public function test_discovery_lists_public_and_private_tournaments_with_visibility(): void
    {
        $organizer = User::factory()->create();

        $publicTournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Public Cup',
            'status' => 'registration_open',
            'visibility' => 'public',
            'starts_at' => now()->addDay(),
        ]);

        $privateTournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Private Test Cup',
            'status' => 'registration_open',
            'visibility' => 'private',
            'starts_at' => now()->addDays(2),
        ]);

        $discoveryResponse = $this->getJson('/api/v1/tournaments?per_page=100')
            ->assertOk();
        $discoveryIds = collect($discoveryResponse->json('data'))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id);

        $this->assertTrue($discoveryIds->contains((int) $publicTournament->id));
        $this->assertTrue($discoveryIds->contains((int) $privateTournament->id));
        $this->assertSame(
            'private',
            collect($discoveryResponse->json('data'))
                ->firstWhere('id', $privateTournament->id)['visibility'] ?? null
        );

        Sanctum::actingAs($organizer);

        $ownerIds = collect($this->getJson('/api/v1/tournaments?scope=your&per_page=100')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id);

        $this->assertTrue($ownerIds->contains((int) $publicTournament->id));
        $this->assertTrue($ownerIds->contains((int) $privateTournament->id));
    }

    public function test_can_list_tournaments_with_filters_and_search(): void
    {
        $organizer = User::factory()->create();
        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);
        $type = TournamentType::query()->create(['name' => 'Official']);
        $format = TournamentFormat::query()->create(['name' => 'Swiss']);

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Alpha Cup',
            'summary' => 'First event',
            'status' => 'ongoing',
        ]);

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Beta Cup',
            'summary' => 'Second event',
            'status' => 'draft',
        ]);

        $response = $this->getJson('/api/v1/tournaments?status=ongoing&search=Alpha');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Alpha Cup')
            ->assertJsonPath('data.0.status', 'ongoing');
    }

    public function test_tournament_scope_ongoing_returns_started_or_ongoing_non_historical_items(): void
    {
        $organizer = User::factory()->create();

        $ongoingByStatus = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Ongoing By Status',
            'status' => 'ongoing',
            'starts_at' => now()->addDay(),
        ]);

        $startedByDate = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Started By Date',
            'status' => 'registration_open',
            'starts_at' => now()->subHour(),
        ]);

        $upcoming = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Upcoming Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);

        $historical = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Historical Cup',
            'status' => 'completed',
            'starts_at' => now()->subDays(2),
        ]);

        $response = $this->getJson('/api/v1/tournaments?scope=ongoing&per_page=100');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id);

        $this->assertTrue($ids->contains((int) $ongoingByStatus->id));
        $this->assertTrue($ids->contains((int) $startedByDate->id));
        $this->assertFalse($ids->contains((int) $upcoming->id));
        $this->assertFalse($ids->contains((int) $historical->id));
    }

    public function test_tournament_scope_joined_requires_auth_and_returns_only_joined_non_historical_items(): void
    {
        $organizer = User::factory()->create();
        $viewer = User::factory()->create();
        $viewerProfileId = $this->ensureAccountProfileId($viewer);

        $joinedActive = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Joined Active Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);

        $joinedHistorical = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Joined Historical Cup',
            'status' => 'completed',
            'starts_at' => now()->subDays(2),
        ]);

        $notJoined = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Not Joined Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(2),
        ]);

        TournamentPlayer::query()->create([
            'tournament_id' => $joinedActive->id,
            'user_id' => $viewer->id,
            'player_profile_id' => $viewerProfileId,
            'status' => 'active',
        ]);

        TournamentPlayer::query()->create([
            'tournament_id' => $joinedHistorical->id,
            'user_id' => $viewer->id,
            'player_profile_id' => $viewerProfileId,
            'status' => 'active',
        ]);

        $guestResponse = $this->getJson('/api/v1/tournaments?scope=joined');
        $guestResponse->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        Sanctum::actingAs($viewer);

        $response = $this->getJson('/api/v1/tournaments?scope=joined&per_page=100');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id);

        $this->assertTrue($ids->contains((int) $joinedActive->id));
        $this->assertFalse($ids->contains((int) $joinedHistorical->id));
        $this->assertFalse($ids->contains((int) $notJoined->id));
    }

    public function test_tournament_scope_your_returns_only_own_non_historical_items(): void
    {
        $owner = User::factory()->create();
        $otherOrganizer = User::factory()->create();

        $ownerActive = Tournament::query()->create([
            'organizer_user_id' => $owner->id,
            'title' => 'Owner Active Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);

        $ownerHistorical = Tournament::query()->create([
            'organizer_user_id' => $owner->id,
            'title' => 'Owner Historical Cup',
            'status' => 'completed',
            'starts_at' => now()->subDays(3),
        ]);

        $otherOrganizerActive = Tournament::query()->create([
            'organizer_user_id' => $otherOrganizer->id,
            'title' => 'Other Organizer Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(2),
        ]);

        Sanctum::actingAs($owner);

        $response = $this->getJson('/api/v1/tournaments?scope=your&per_page=100');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id);

        $this->assertTrue($ids->contains((int) $ownerActive->id));
        $this->assertFalse($ids->contains((int) $ownerHistorical->id));
        $this->assertFalse($ids->contains((int) $otherOrganizerActive->id));
    }

    public function test_tournament_index_clamps_page_to_last_page_when_out_of_range(): void
    {
        $organizer = User::factory()->create();

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Clamp One',
            'status' => 'registration_open',
            'starts_at' => now()->addDay(),
        ]);

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Clamp Two',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(2),
        ]);

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Clamp Three',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(3),
        ]);

        $response = $this->getJson('/api/v1/tournaments?scope=upcoming&per_page=2&page=5');

        $response->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonCount(1, 'data');
    }

    public function test_can_show_tournament_details(): void
    {
        $organizer = User::factory()->create();
        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);
        $type = TournamentType::query()->create(['name' => 'Official']);
        $format = TournamentFormat::query()->create(['name' => 'Swiss']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Showcase Cup',
            'status' => 'draft',
        ]);

        $response = $this->getJson("/api/v1/tournaments/{$tournament->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $tournament->id)
            ->assertJsonPath('data.organizer_user.id', $organizer->id)
            ->assertJsonPath('data.category.id', $category->id)
            ->assertJsonPath('data.type.id', $type->id)
            ->assertJsonPath('data.format.id', $format->id);
    }

    public function test_private_tournament_overview_is_public_but_nested_content_requires_access(): void
    {
        $organizer = User::factory()->create();
        $participant = User::factory()->create();
        $unrelatedViewer = User::factory()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Private Detail Cup',
            'status' => 'ongoing',
            'visibility' => 'private',
        ]);

        TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $participant->id,
            'player_profile_id' => $this->ensureAccountProfileId($participant),
            'status' => 'active',
        ]);

        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.visibility', 'private')
            ->assertJsonPath('data.viewer_can_access_private_content', false);
        $this->getJson("/api/v1/tournaments/{$tournament->id}/rounds")->assertNotFound();

        Sanctum::actingAs($unrelatedViewer);
        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.viewer_can_access_private_content', false);
        $this->getJson("/api/v1/tournaments/{$tournament->id}/players")->assertNotFound();

        Sanctum::actingAs($participant);
        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.visibility', 'private')
            ->assertJsonPath('data.viewer_can_access_private_content', true);
        $this->getJson("/api/v1/tournaments/{$tournament->id}/rounds")->assertOk();

        Sanctum::actingAs($organizer);
        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.viewer_can_access_private_content', true);
    }

    public function test_guest_cannot_create_tournament(): void
    {
        $response = $this->postJson('/api/v1/tournaments', [
            'title' => 'No Auth Cup',
        ]);

        $response->assertUnauthorized();
    }

    public function test_organizer_can_create_tournament(): void
    {
        $user = $this->createActiveOrganizer();
        Sanctum::actingAs($user);

        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);
        $type = TournamentType::query()->create(['name' => 'Official']);
        $format = TournamentFormat::query()->create(['name' => 'Swiss']);

        $response = $this->postJson('/api/v1/tournaments', [
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Create Cup',
            'summary' => 'Created via API',
            // PRD-26: publish now requires banner+location (covered by TournamentCreationRequiredFieldsTest);
            // this persistence test creates a draft, which is exempt.
            'status' => 'draft',
            'max_players' => 16,
            'has_placement_matches' => true,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.title', 'Create Cup')
            ->assertJsonPath('data.organizer_user.id', $user->id);

        $this->assertDatabaseHas('tournaments', [
            'title' => 'Create Cup',
            'organizer_user_id' => $user->id,
            'status' => 'draft',
        ]);
    }

    public function test_double_stage_create_requires_elimination_finals_format(): void
    {
        $organizer = $this->createActiveOrganizer();
        Sanctum::actingAs($organizer);

        TournamentType::query()->create(['name' => 'double_stage']);
        TournamentFormat::query()->create(['name' => 'swiss']);

        $response = $this->postJson('/api/v1/tournaments', [
            'title' => 'Invalid Double Stage Finals Cup',
            'type_name' => 'double_stage',
            'format_name' => 'swiss',
            'double_stage_group_size' => 4,
            'double_stage_advance_per_group' => 2,
            'double_stage_group_format_name' => 'swiss',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['format_name']);
    }

    public function test_double_stage_create_persists_group_and_swiss_settings(): void
    {
        $organizer = $this->createActiveOrganizer();
        Sanctum::actingAs($organizer);

        TournamentType::query()->create(['name' => 'double_stage']);
        TournamentFormat::query()->create(['name' => 'single_elimination']);
        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);

        $response = $this->postJson('/api/v1/tournaments', [
            'title' => 'Double Stage Swiss Group Cup',
            'status' => 'draft', // PRD-26: settings-persistence test, exempt from publish banner/location.
            'type_name' => 'double_stage',
            'format_name' => 'single_elimination',
            'double_stage_group_size' => 6,
            'double_stage_advance_per_group' => 2,
            'double_stage_group_format_name' => 'swiss',
            'swiss_points_match_win' => 3,
            'swiss_points_match_tie' => 1,
            'swiss_points_game_win' => 0,
            'swiss_points_game_tie' => 0,
            'swiss_points_bye' => 3,
            'swiss_ranking_mode' => 'match_wins',
            'swiss_tie_break_1' => 'game_set_difference',
            'swiss_tie_break_2' => 'game_set_wins',
            'swiss_tie_break_3' => 'median_buchholz',
        ]);

        $response->assertCreated();
        $tournamentId = (int) $response->json('data.id');

        $this->assertDatabaseHas('tournament_double_stage_settings', [
            'tournament_id' => $tournamentId,
            'group_size' => 6,
            'advance_per_group' => 2,
            'group_stage_format_id' => $swiss->id,
        ]);

        $this->assertDatabaseHas('tournament_swiss_settings', [
            'tournament_id' => $tournamentId,
            'points_match_win' => '3.00',
            'points_match_tie' => '1.00',
            'points_game_win' => '0.00',
            'points_game_tie' => '0.00',
            'points_bye' => '3.00',
            'ranking_mode' => 'match_wins',
            'tie_break_1' => 'game_set_difference',
            'tie_break_2' => 'game_set_wins',
            'tie_break_3' => 'median_buchholz',
        ]);

        $this->assertNotNull(TournamentDoubleStageSetting::query()->where('tournament_id', $tournamentId)->first());
        $this->assertNotNull(TournamentSwissSetting::query()->where('tournament_id', $tournamentId)->first());
    }

    public function test_double_stage_tournament_detail_exposes_group_stage_format(): void
    {
        $organizer = User::factory()->create();
        $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);
        $singleElimination = TournamentFormat::query()->create(['name' => 'single_elimination']);
        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'type_id' => $doubleStage->id,
            'format_id' => $singleElimination->id,
            'title' => 'Double Stage Detail Cup',
            'status' => 'registration_open',
        ]);

        TournamentDoubleStageSetting::query()->create([
            'tournament_id' => $tournament->id,
            'group_size' => 6,
            'advance_per_group' => 2,
            'group_stage_format_id' => $swiss->id,
        ]);

        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.double_stage_settings.group_stage_format.id', $swiss->id)
            ->assertJsonPath('data.double_stage_settings.group_stage_format.name', 'swiss');
    }

    public function test_single_stage_round_robin_create_persists_scoring_and_tie_break_settings(): void
    {
        $organizer = $this->createActiveOrganizer();
        Sanctum::actingAs($organizer);

        TournamentType::query()->create(['name' => 'single_stage']);
        TournamentFormat::query()->create(['name' => 'round_robin']);

        $response = $this->postJson('/api/v1/tournaments', [
            'title' => 'Round Robin Tie Break Cup',
            'status' => 'draft', // PRD-26: settings-persistence test, exempt from publish banner/location.
            'type_name' => 'single_stage',
            'format_name' => 'round_robin',
            'round_robin_rounds_per_opponent' => 2,
            'round_robin_ranking_mode' => 'standings_points',
            'round_robin_points_match_win' => 2,
            'round_robin_points_match_tie' => 1,
            'round_robin_points_game_win' => 0.5,
            'round_robin_points_game_tie' => 0.25,
            'round_robin_points_bye' => 2,
            'round_robin_tie_break_1' => 'game_set_difference',
            'round_robin_tie_break_2' => 'wins_vs_tied_participants',
            'round_robin_tie_break_3' => 'game_set_wins',
        ]);

        $response->assertCreated();
        $tournamentId = (int) $response->json('data.id');

        $this->assertDatabaseHas('tournament_round_robin_settings', [
            'tournament_id' => $tournamentId,
            'rounds_per_opponent' => 2,
            'ranking_mode' => 'standings_points',
            'points_match_win' => '2.00',
            'points_match_tie' => '1.00',
            'points_game_win' => '0.50',
            'points_game_tie' => '0.25',
            'points_bye' => '2.00',
            'tie_break_1' => 'game_set_difference',
            'tie_break_2' => 'wins_vs_tied_participants',
            'tie_break_3' => 'game_set_wins',
        ]);

        $this->assertNotNull(
            TournamentRoundRobinSetting::query()->where('tournament_id', $tournamentId)->first()
        );
    }

    public function test_organizer_cannot_create_tournament_with_past_start_date(): void
    {
        $user = $this->createActiveOrganizer();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/tournaments', [
            'title' => 'Past Date Cup',
            'starts_at' => now()->subDay()->toDateString(),
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_at']);
    }

    public function test_organizer_can_create_tournament_with_banner_upload(): void
    {
        Storage::fake('public');

        $user = $this->createActiveOrganizer();
        Sanctum::actingAs($user);

        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);
        $type = TournamentType::query()->create(['name' => 'Official']);
        $format = TournamentFormat::query()->create(['name' => 'Swiss']);
        $banner = UploadedFile::fake()->image('banner.jpg', 1200, 600);

        $response = $this->post('/api/v1/tournaments', [
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Banner Cup',
            'status' => 'draft', // PRD-26: banner-upload test; draft exempts the location requirement.
            'banner' => $banner,
        ], [
            'Accept' => 'application/json',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.title', 'Banner Cup');

        $bannerPath = $response->json('data.banner_path');
        $this->assertIsString($bannerPath);
        $this->assertNotSame('', trim((string) $bannerPath));
        Storage::disk('public')->assertExists((string) $bannerPath);
        $response->assertJsonPath('data.banner_url', Storage::disk('public')->url((string) $bannerPath));
    }

    public function test_authenticated_user_can_update_and_delete_tournament(): void
    {
        Storage::fake('public');

        $user = $this->createActiveOrganizer();
        Sanctum::actingAs($user);

        $bannerPath = 'tournament-banners/mutable/banner.jpg';
        $paymentProofPath = 'tournament-payments/mutable-proof.png';
        Storage::disk('public')->put($bannerPath, 'banner');
        Storage::disk('public')->put($paymentProofPath, 'proof');

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $user->id,
            'title' => 'Mutable Cup',
            'status' => 'draft',
            'banner_path' => $bannerPath,
        ]);

        TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $user->id,
            'player_profile_id' => $this->ensureAccountProfileId($user),
            'status' => 'active',
            'payment_proof_path' => $paymentProofPath,
        ]);

        $updateResponse = $this->patchJson("/api/v1/tournaments/{$tournament->id}", [
            'title' => 'Mutable Cup Updated',
            'status' => 'registration_open',
        ]);

        $updateResponse->assertOk()
            ->assertJsonPath('data.title', 'Mutable Cup Updated')
            ->assertJsonPath('data.status', 'registration_open');

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'title' => 'Mutable Cup Updated',
            'status' => 'registration_open',
        ]);

        $deleteResponse = $this->deleteJson("/api/v1/tournaments/{$tournament->id}");
        $deleteResponse->assertNoContent();

        $this->assertDatabaseMissing('tournaments', [
            'id' => $tournament->id,
        ]);
        Storage::disk('public')->assertMissing($bannerPath);
        Storage::disk('public')->assertMissing($paymentProofPath);
    }

    public function test_organizer_can_change_visibility_while_tournament_is_ongoing(): void
    {
        $organizer = $this->createActiveOrganizer();
        Sanctum::actingAs($organizer);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Live Visibility Cup',
            'status' => 'ongoing',
            'visibility' => 'public',
        ]);

        $this->patchJson("/api/v1/tournaments/{$tournament->id}", [
            'visibility' => 'private',
        ])->assertOk()
            ->assertJsonPath('data.visibility', 'private');

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'status' => 'ongoing',
            'visibility' => 'private',
        ]);
    }

    public function test_organizer_cannot_delete_ongoing_tournament(): void
    {
        $user = $this->createActiveOrganizer();
        Sanctum::actingAs($user);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $user->id,
            'title' => 'Started Cup',
            'status' => 'ongoing',
        ]);

        $this->deleteJson("/api/v1/tournaments/{$tournament->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
        ]);
    }

    public function test_admin_can_delete_any_tournament(): void
    {
        $organizer = $this->createActiveOrganizer();
        $admin = User::factory()->create();
        Role::findOrCreate('admin', 'sanctum');
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Admin Delete Cup',
            'status' => 'ongoing',
        ]);

        $this->deleteJson("/api/v1/tournaments/{$tournament->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('tournaments', [
            'id' => $tournament->id,
        ]);
    }

    public function test_tournament_detail_exposes_viewer_can_delete_for_authorized_actor(): void
    {
        $organizer = $this->createActiveOrganizer();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Delete Capability Cup',
            'status' => 'registration_open',
        ]);

        Sanctum::actingAs($organizer);
        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.viewer_can_delete', true);

        $tournament->update(['status' => 'ongoing']);

        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.viewer_can_delete', false);

        $admin = User::factory()->create();
        Role::findOrCreate('admin', 'sanctum');
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);
        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.viewer_can_delete', true);
    }

    public function test_updating_draft_tournament_rejects_past_start_date(): void
    {
        $user = $this->createActiveOrganizer();
        Sanctum::actingAs($user);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $user->id,
            'title' => 'Draft Update Date Cup',
            'status' => 'draft',
            'starts_at' => now()->addDay(),
        ]);

        $response = $this->patchJson("/api/v1/tournaments/{$tournament->id}", [
            'starts_at' => now()->subDay()->toDateString(),
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_at']);
    }

    public function test_updating_ongoing_tournament_allows_past_start_date(): void
    {
        $user = $this->createActiveOrganizer();
        Sanctum::actingAs($user);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $user->id,
            'title' => 'Ongoing Update Date Cup',
            'status' => 'ongoing',
            'starts_at' => now()->subHours(2),
        ]);

        $pastDate = now()->subDays(2)->toDateString();

        $response = $this->patchJson("/api/v1/tournaments/{$tournament->id}", [
            'starts_at' => $pastDate,
        ]);

        $response->assertOk();

        $updated = $tournament->fresh();
        $this->assertSame($pastDate, $updated?->starts_at?->toDateString());
    }

    public function test_authenticated_user_cannot_change_tournament_format_after_creation(): void
    {
        $user = $this->createActiveOrganizer();
        Sanctum::actingAs($user);

        $singleStage = TournamentType::query()->create(['name' => 'single_stage']);
        $doubleStage = TournamentType::query()->create(['name' => 'double_stage']);
        $swiss = TournamentFormat::query()->create(['name' => 'swiss']);
        $singleElimination = TournamentFormat::query()->create(['name' => 'single_elimination']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $user->id,
            'type_id' => $singleStage->id,
            'format_id' => $swiss->id,
            'title' => 'Locked Format Cup',
            'status' => 'draft',
        ]);

        $response = $this->patchJson("/api/v1/tournaments/{$tournament->id}", [
            'type_name' => 'double_stage',
            'format_name' => 'single_elimination',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['type_name', 'format_name']);

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id,
            'type_id' => $singleStage->id,
            'format_id' => $swiss->id,
        ]);

        $this->assertDatabaseMissing('tournaments', [
            'id' => $tournament->id,
            'type_id' => $doubleStage->id,
            'format_id' => $singleElimination->id,
        ]);
    }

    public function test_organizer_can_remove_existing_tournament_banner(): void
    {
        Storage::fake('public');

        $user = $this->createActiveOrganizer();
        Sanctum::actingAs($user);

        $oldBannerPath = 'tournament-banners/legacy/banner.jpg';
        Storage::disk('public')->put($oldBannerPath, 'legacy');

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $user->id,
            'title' => 'Banner Remove Cup',
            'status' => 'draft',
            'banner_path' => $oldBannerPath,
        ]);

        $response = $this->patchJson("/api/v1/tournaments/{$tournament->id}", [
            'remove_banner' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.banner_path', null)
            ->assertJsonPath('data.banner_url', null);

        Storage::disk('public')->assertMissing($oldBannerPath);
    }

    public function test_tournament_validation_and_resource_shape_are_stable(): void
    {
        $organizer = $this->createActiveOrganizer();
        Sanctum::actingAs($organizer);

        $invalid = $this->postJson('/api/v1/tournaments', [
            'title' => 'Invalid Cup',
            'status' => 'not_a_real_status',
        ]);

        $invalid->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $created = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Shape Cup',
            'status' => 'draft',
        ]);

        $show = $this->getJson("/api/v1/tournaments/{$created->id}");
        $show->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'organizer_user_id',
                    'title',
                    'status',
                    'visibility',
                    'players_count',
                    'organizer_user',
                    'created_at',
                    'updated_at',
                ],
            ]);
    }

    public function test_player_admin_and_moderator_cannot_create_tournaments(): void
    {
        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);
        $type = TournamentType::query()->create(['name' => 'Official']);
        $format = TournamentFormat::query()->create(['name' => 'Swiss']);

        Role::findOrCreate('player', 'sanctum');
        Role::findOrCreate('admin', 'sanctum');
        Role::findOrCreate('moderator', 'sanctum');

        $payload = [
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Restricted Create Cup',
            // PRD-26: draft skips the publish-only banner/location rules so this asserts the
            // role gate (403), not field validation.
            'status' => 'draft',
        ];

        $player = User::factory()->create();
        $player->assignRole('player');
        Sanctum::actingAs($player);
        $this->postJson('/api/v1/tournaments', $payload)->assertForbidden();

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/tournaments', $payload)->assertForbidden();

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');
        Sanctum::actingAs($moderator);
        $this->postJson('/api/v1/tournaments', $payload)->assertForbidden();
    }

    public function test_organizer_with_expired_lifecycle_cannot_create_tournament(): void
    {
        $user = $this->createActiveOrganizer(now()->subDay()->toDateString());
        Sanctum::actingAs($user);
        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);
        $type = TournamentType::query()->create(['name' => 'Official']);
        $format = TournamentFormat::query()->create(['name' => 'Swiss']);

        $this->postJson('/api/v1/tournaments', [
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Expired Organizer Cup',
            // PRD-26: draft skips publish-only banner/location rules so this asserts the grant gate.
            'status' => 'draft',
        ])->assertForbidden();
    }

    public function test_tournament_creation_does_not_extend_organizer_grant_validity(): void
    {
        // PRD-05: creating a tournament must NOT silently renew the grant to +365 days,
        // otherwise an active creator's grant could never lapse and downgrade.
        $expiry = now()->addDays(30)->toDateString();
        $user = $this->createActiveOrganizer($expiry);
        Sanctum::actingAs($user);
        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);
        $type = TournamentType::query()->create(['name' => 'Official']);
        $format = TournamentFormat::query()->create(['name' => 'Swiss']);

        $this->postJson('/api/v1/tournaments', [
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Renewal Cup',
            'status' => 'draft', // PRD-26: grant-behaviour test, exempt from publish banner/location.
        ])->assertCreated();

        $this->assertDatabaseHas('organizer_grants', [
            'user_id' => $user->id,
            'status' => 'active',
        ]);

        // Validity is preserved, not pushed out to +365 days.
        $grant = OrganizerGrant::query()->where('user_id', $user->id)->first();
        $this->assertSame($expiry, $grant?->valid_until?->toDateString());
    }

    public function test_can_show_tournament_by_custom_slug(): void
    {
        $organizer = User::factory()->create();
        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Slug Cup',
            'slug' => 'slug-cup',
            'status' => 'draft',
        ]);

        $response = $this->getJson('/api/v1/tournaments/slug-cup');

        $response->assertOk()
            ->assertJsonPath('data.id', $tournament->id)
            ->assertJsonPath('data.slug', 'slug-cup');
    }

    public function test_authenticated_viewer_receives_registration_and_viewer_player_context(): void
    {
        $organizer = User::factory()->create();
        $viewer = User::factory()->create();
        $viewerProfileId = $this->ensureAccountProfileId($viewer);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Viewer Context Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => true,
            'check_in_admin_only' => true,
            'check_in_duration' => 60,
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $viewer->id,
            'player_profile_id' => $viewerProfileId,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($viewer);

        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.registration.require_check_in', true)
            ->assertJsonPath('data.registration.check_in_admin_only', true)
            ->assertJsonPath('data.viewer_can_open', false)
            ->assertJsonPath('data.viewer_requires_check_in', true)
            ->assertJsonPath('data.viewer_waiting_for_admin_check_in', true)
            ->assertJsonPath('data.viewer_player.id', $player->id)
            ->assertJsonPath('data.viewer_player.status', 'pending');
    }

    public function test_authenticated_checked_in_viewer_receives_open_context_flags(): void
    {
        $organizer = User::factory()->create();
        $viewer = User::factory()->create();
        $viewerProfileId = $this->ensureAccountProfileId($viewer);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Viewer Open Context Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => true,
            'check_in_admin_only' => false,
            'check_in_duration' => 60,
        ]);

        TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $viewer->id,
            'player_profile_id' => $viewerProfileId,
            'status' => 'active',
            'checked_in_at' => now(),
            'checked_in_by' => $viewer->id,
        ]);

        Sanctum::actingAs($viewer);

        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.viewer_can_open', true)
            ->assertJsonPath('data.viewer_requires_check_in', false)
            ->assertJsonPath('data.viewer_waiting_for_admin_check_in', false);
    }

    public function test_authenticated_pending_viewer_receives_self_check_in_context_flags(): void
    {
        $organizer = User::factory()->create();
        $viewer = User::factory()->create();
        $viewerProfileId = $this->ensureAccountProfileId($viewer);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Viewer Self Check-In Context Cup',
            'status' => 'registration_open',
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'open_signup',
            'require_check_in' => true,
            'check_in_admin_only' => false,
            'check_in_duration' => 60,
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $viewer->id,
            'player_profile_id' => $viewerProfileId,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($viewer);

        $this->getJson("/api/v1/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.viewer_can_open', false)
            ->assertJsonPath('data.viewer_requires_check_in', true)
            ->assertJsonPath('data.viewer_waiting_for_admin_check_in', false)
            ->assertJsonPath('data.viewer_player.id', $player->id)
            ->assertJsonPath('data.viewer_player.status', 'pending');
    }

    public function test_authenticated_viewer_can_list_public_tournaments_without_active_profile_abort(): void
    {
        $organizer = User::factory()->create();
        $viewer = User::factory()->create();
        $viewerProfileId = $this->ensureAccountProfileId($viewer);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Viewer List Cup',
            'status' => 'registration_open',
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $viewer->id,
            'player_profile_id' => $viewerProfileId,
            'status' => 'active',
        ]);

        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/tournaments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $tournament->id)
            ->assertJsonPath('data.0.viewer_player.id', $player->id)
            ->assertJsonPath('data.0.viewer_player.status', 'active');
    }

    public function test_duplicate_tournament_slug_is_rejected_on_create(): void
    {
        $user = $this->createActiveOrganizer();
        Sanctum::actingAs($user);
        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);
        $type = TournamentType::query()->create(['name' => 'Official']);
        $format = TournamentFormat::query()->create(['name' => 'Swiss']);

        $payload = [
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Slugged Cup',
            'slug' => 'slugged-cup',
            'status' => 'draft', // PRD-26: slug-uniqueness test, exempt from publish banner/location.
        ];

        $this->postJson('/api/v1/tournaments', $payload)->assertCreated();
        $this->postJson('/api/v1/tournaments', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['slug']);
    }

    private function createActiveOrganizer(?string $validUntil = null): User
    {
        Role::findOrCreate('organizer', 'sanctum');
        $user = User::factory()->create();
        $user->assignRole('organizer');

        OrganizerGrant::query()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'valid_until' => $validUntil ?? now()->addDays(365)->toDateString(),
            'last_renewed_at' => now(),
            // Match the real grant-approval flow (TournamentRequestController), which seeds
            // five free creations; without it every create charges the (unfunded) wallet.
            'free_tournament_creations_remaining' => 5,
        ]);

        return $user;
    }

    private function ensureAccountProfileId(User $user): int
    {
        return (int) app(PlayerProfileSyncService::class)
            ->ensureAccountProfileFor($user)
            ->id;
    }
}
