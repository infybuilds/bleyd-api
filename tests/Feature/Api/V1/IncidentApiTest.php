<?php

namespace Tests\Feature\Api\V1;

use App\Models\Battle;
use App\Models\IncidentReport;
use App\Models\IncidentReportComment;
use App\Models\PlayerProfile;
use App\Models\RankingBoard;
use App\Models\RankingHistory;
use App\Models\RankingScore;
use App\Models\RankingType;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use App\Notifications\Incident\IncidentReportDecisionNotification;
use App\Notifications\Incident\IncidentReportResponseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IncidentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_incident_endpoints(): void
    {
        $this->getJson('/api/v1/incidents/reports')
            ->assertUnauthorized();
    }

    public function test_authenticated_user_can_list_show_and_filter_incident_comments(): void
    {
        $reporter = User::factory()->create();
        $reported = User::factory()->create();
        $outsider = User::factory()->create();

        $visibleReport = IncidentReport::query()->create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'source_type' => 'other',
            'source_id' => null,
            'category' => 'harassment',
            'status' => 'open',
            'severity' => 'medium',
            'details' => 'Visible report',
        ]);

        $hiddenReport = IncidentReport::query()->create([
            'reporter_user_id' => $outsider->id,
            'reported_user_id' => null,
            'source_type' => 'other',
            'source_id' => null,
            'category' => 'other',
            'status' => 'open',
            'severity' => 'low',
            'details' => 'Hidden report',
        ]);

        IncidentReportComment::query()->create([
            'report_id' => $visibleReport->id,
            'author_user_id' => $reporter->id,
            'comment' => 'Internal note',
            'is_internal' => true,
        ]);

        IncidentReportComment::query()->create([
            'report_id' => $visibleReport->id,
            'author_user_id' => $reported->id,
            'comment' => 'Public reply',
            'is_internal' => false,
        ]);

        Sanctum::actingAs($reporter);

        $this->getJson('/api/v1/incidents/reports')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $visibleReport->id);

        $this->getJson('/api/v1/incidents/reports?status=open')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'open');

        $this->getJson("/api/v1/incidents/reports/{$visibleReport->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $visibleReport->id);

        $this->getJson("/api/v1/incidents/reports/{$hiddenReport->id}")
            ->assertForbidden();

        $this->getJson("/api/v1/incidents/reports/{$visibleReport->id}/comments")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson("/api/v1/incidents/reports/{$visibleReport->id}/comments?is_internal=0")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_internal', false);
    }

    public function test_incident_validation_errors_and_resource_shape_are_stable(): void
    {
        $reporter = User::factory()->create();
        Sanctum::actingAs($reporter);

        $report = IncidentReport::query()->create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => null,
            'source_type' => 'other',
            'source_id' => null,
            'category' => 'other',
            'status' => 'open',
            'severity' => 'low',
            'details' => 'Shape validation report',
        ]);

        $this->getJson('/api/v1/incidents/reports?severity=not_valid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['severity']);

        $show = $this->getJson("/api/v1/incidents/reports/{$report->id}");
        $show->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'reporter_user_id',
                    'reporter_is_anonymous',
                    'source_type',
                    'category',
                    'status',
                    'severity',
                    'reporter_user',
                    'created_at',
                    'updated_at',
                ],
            ]);
    }

    public function test_reported_user_sees_reporter_as_anonymous(): void
    {
        $reporter = User::factory()->create();
        $reported = User::factory()->create();

        $report = IncidentReport::query()->create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'source_type' => 'battle',
            'source_id' => 99,
            'category' => 'duel_dispute',
            'status' => 'open',
            'severity' => 'medium',
            'details' => 'Anonymous receiver view test',
        ]);

        Sanctum::actingAs($reported);
        $this->getJson("/api/v1/incidents/reports/{$report->id}")
            ->assertOk()
            ->assertJsonPath('data.reporter_is_anonymous', true)
            ->assertJsonPath('data.reporter_user_id', null)
            ->assertJsonPath('data.reporter_user', null);
    }

    public function test_reported_user_can_appeal_and_admit_non_battle_report(): void
    {
        $reporter = User::factory()->create();
        $reported = User::factory()->create();

        $report = IncidentReport::query()->create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'source_type' => 'other',
            'source_id' => null,
            'category' => 'other',
            'status' => 'open',
            'severity' => 'medium',
            'details' => 'Appeal/admit flow',
        ]);

        Sanctum::actingAs($reported);
        $this->postJson("/api/v1/incidents/reports/{$report->id}/appeal", [
            'message' => 'I want to appeal this report.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'under_review');

        $this->postJson("/api/v1/incidents/reports/{$report->id}/admit", [
            'message' => 'I admit this report.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'closed');

        $this->assertDatabaseHas('incident_report_comments', [
            'report_id' => $report->id,
            'author_user_id' => $reported->id,
            'comment' => 'I want to appeal this report.',
            'is_internal' => false,
        ]);
        $this->assertDatabaseHas('incident_report_comments', [
            'report_id' => $report->id,
            'author_user_id' => $reported->id,
            'comment' => 'I admit this report.',
            'is_internal' => false,
        ]);
        $this->assertSame(
            2,
            DB::table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $reporter->id)
                ->where('type', IncidentReportResponseNotification::class)
                ->count()
        );
    }

    public function test_admitting_duel_report_awards_reporter_with_normal_duel_result(): void
    {
        [$reported, $reportedProfile] = $this->createUserWithProfile([
            'blader_name' => 'reported-admit',
        ]);
        [$reporter, $reporterProfile] = $this->createUserWithProfile([
            'blader_name' => 'reporter-admit',
        ]);

        $ruleset = RankingType::query()->create([
            'code' => 'duel_ranking',
            'name' => 'Duel Ranking',
            'source_domain' => 'battle',
            'is_active' => true,
        ]);
        $board = RankingBoard::query()->create([
            'ruleset_id' => $ruleset->id,
            'scope_level' => 'global',
            'is_active' => true,
        ]);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $reporter->id,
            'player_profile_id' => $reporterProfile->id,
            'points' => 0,
            'wins' => 0,
            'losses' => 0,
            'draws' => 0,
            'matches_played' => 0,
            'win_streak' => 0,
            'rank_position' => 1,
            'last_activity_at' => now(),
        ]);
        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $reported->id,
            'player_profile_id' => $reportedProfile->id,
            'points' => 8,
            'wins' => 0,
            'losses' => 0,
            'draws' => 0,
            'matches_played' => 0,
            'win_streak' => 0,
            'rank_position' => 2,
            'last_activity_at' => now(),
        ]);

        $battle = Battle::query()->create([
            'user_id' => $reported->id,
            'player_profile_id' => $reportedProfile->id,
            'challenger_id' => $reporter->id,
            'challenger_profile_id' => $reporterProfile->id,
            'battle_code' => 'ADMITD1',
            'status' => 'reported',
            'mode' => 'instant',
            'started_at' => now()->subMinutes(6),
            'ended_at' => now()->subMinute(),
        ]);

        $report = IncidentReport::query()->create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'source_type' => 'battle',
            'source_id' => $battle->id,
            'category' => 'duel_dispute',
            'status' => 'open',
            'severity' => 'medium',
            'details' => 'Admit should concede the duel.',
        ]);

        Sanctum::actingAs($reported);

        $this->postJson("/api/v1/incidents/reports/{$report->id}/admit", [
            'message' => 'I admit this report.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'closed');

        $this->assertDatabaseHas('battles', [
            'id' => $battle->id,
            'status' => 'game_over',
            'winner_user_id' => $reporter->id,
            'loser_user_id' => $reported->id,
            'winner_profile_id' => $reporterProfile->id,
            'loser_profile_id' => $reportedProfile->id,
            'winner_validated' => true,
            'challenger_validated' => true,
            'result_conflict_count' => 0,
        ]);

        $this->assertDatabaseHas('ranking_scores', [
            'leaderboard_id' => $board->id,
            'player_profile_id' => $reporterProfile->id,
            'points' => 5.00,
            'wins' => 1,
            'losses' => 0,
            'matches_played' => 1,
            'win_streak' => 1,
        ]);
        $this->assertDatabaseHas('ranking_scores', [
            'leaderboard_id' => $board->id,
            'player_profile_id' => $reportedProfile->id,
            'points' => 3.00,
            'wins' => 0,
            'losses' => 1,
            'matches_played' => 1,
            'win_streak' => 0,
        ]);
        $this->assertDatabaseHas('ranking_history', [
            'leaderboard_id' => $board->id,
            'player_profile_id' => $reporterProfile->id,
            'source_type' => 'battle',
            'source_id' => $battle->id,
            'points_delta' => 5.00,
        ]);
        $this->assertDatabaseHas('ranking_history', [
            'leaderboard_id' => $board->id,
            'player_profile_id' => $reportedProfile->id,
            'source_type' => 'battle',
            'source_id' => $battle->id,
            'points_delta' => -5.00,
        ]);

        $this->postJson("/api/v1/incidents/reports/{$report->id}/admit", [
            'message' => 'I admit this report.',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertSame(2, RankingHistory::query()
            ->where('source_type', 'battle')
            ->where('source_id', $battle->id)
            ->count());
    }

    public function test_admin_can_list_unrelated_reports_for_moderation(): void
    {
        $admin = User::factory()->create();
        Role::findOrCreate('admin', 'sanctum');
        $admin->assignRole('admin');

        $reporter = User::factory()->create();
        $reported = User::factory()->create();

        $report = IncidentReport::query()->create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'source_type' => 'battle',
            'source_id' => 96,
            'category' => 'duel_dispute',
            'status' => 'open',
            'severity' => 'medium',
            'details' => 'Admin moderation visibility',
        ]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/incidents/reports')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $report->id);
    }

    public function test_admin_can_decide_report_and_apply_penalty_points(): void
    {
        $admin = User::factory()->create();
        Role::findOrCreate('admin', 'sanctum');
        $admin->assignRole('admin');

        $reporter = User::factory()->create();
        $reported = User::factory()->create();

        $report = IncidentReport::query()->create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'source_type' => 'battle',
            'source_id' => 97,
            'category' => 'duel_dispute',
            'status' => 'under_review',
            'severity' => 'medium',
            'details' => 'Decision + penalty flow',
        ]);

        $ruleset = RankingType::query()->create([
            'code' => 'duel_ranking',
            'name' => 'Duel Ranking',
            'source_domain' => 'battle',
            'is_active' => true,
        ]);
        $board = RankingBoard::query()->create([
            'ruleset_id' => $ruleset->id,
            'scope_level' => 'global',
            'is_active' => true,
        ]);
        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $reported->id,
            'points' => 20,
            'wins' => 0,
            'losses' => 0,
            'draws' => 0,
            'matches_played' => 0,
            'win_streak' => 0,
            'rank_position' => 1,
            'last_activity_at' => now(),
        ]);

        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/incidents/reports/{$report->id}/decision", [
            'decision' => 'resolved',
            'decision_note' => 'Confirmed valid after review.',
            'penalty_points' => 7,
        ])->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.resolved_by_user_id', $admin->id)
            ->assertJsonPath('data.reported_user_strike_count', 1);

        $this->assertDatabaseHas('ranking_scores', [
            'leaderboard_id' => $board->id,
            'user_id' => $reported->id,
            'points' => 13.00,
        ]);
        $this->assertDatabaseHas('ranking_history', [
            'leaderboard_id' => $board->id,
            'user_id' => $reported->id,
            'source_type' => 'manual_adjustment',
            'source_id' => $report->id,
        ]);

        $this->assertSame(1, RankingHistory::query()
            ->where('source_type', 'manual_adjustment')
            ->where('source_id', $report->id)
            ->where('user_id', $reported->id)
            ->count());
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $reporter->id,
            'type' => IncidentReportDecisionNotification::class,
        ]);
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $reported->id,
            'type' => IncidentReportDecisionNotification::class,
        ]);
    }

    /**
     * @return array{User, PlayerProfile}
     */
    private function createUserWithProfile(array $attributes = []): array
    {
        $user = User::factory()->create($attributes);
        $profile = app(PlayerProfileSyncService::class)->ensureAccountProfileFor($user);

        return [$user, $profile];
    }
}
