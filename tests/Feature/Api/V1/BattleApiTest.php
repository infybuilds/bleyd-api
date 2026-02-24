<?php

namespace Tests\Feature\Api\V1;

use App\Models\Battle;
use App\Models\User;
use App\Notifications\Incident\IncidentReportSubmittedNotification;
use App\Services\Battle\BattleInviteTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BattleApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_user_can_request_daily_battle_invite_token(): void
    {
        $user = User::factory()->create([
            'username' => 'invite-owner',
        ]);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/duels/invite');

        $response->assertOk()
            ->assertJsonPath('data.username', 'invite-owner')
            ->assertJsonStructure([
                'data' => ['invite_token', 'invite_url', 'username'],
            ]);
        $this->assertStringContainsString('duel_invite=', (string) $response->json('data.invite_url'));

        $token = $response->json('data.invite_token');
        $resolvedUser = app(BattleInviteTokenService::class)->resolve($token);

        $this->assertNotNull($resolvedUser);
        $this->assertSame($user->id, $resolvedUser->id);
    }

    public function test_can_create_pending_battle_challenge_from_invite_token(): void
    {
        $challenger = User::factory()->create();
        $target = User::factory()->create();
        $token = app(BattleInviteTokenService::class)->issueFor($target);
        Sanctum::actingAs($challenger);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'invite_token' => $token,
            'duel_mode' => 'instant',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user_id', $target->id)
            ->assertJsonPath('data.challenger_id', $challenger->id)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.duel_mode', 'instant');

        $duelCode = $response->json('data.duel_code');
        $this->assertIsString($duelCode);
        $this->assertSame(8, strlen($duelCode));

        $this->assertDatabaseHas('battles', [
            'user_id' => $target->id,
            'challenger_id' => $challenger->id,
            'status' => 'pending',
            'mode' => 'instant',
        ]);
    }

    public function test_can_create_pending_battle_challenge_from_username(): void
    {
        $challenger = User::factory()->create();
        $target = User::factory()->create([
            'username' => 'target-player',
        ]);
        Sanctum::actingAs($challenger);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'username' => 'target-player',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user_id', $target->id)
            ->assertJsonPath('data.challenger_id', $challenger->id)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.duel_mode', 'beyblade_1v1');
    }

    public function test_user_cannot_challenge_self(): void
    {
        $user = User::factory()->create([
            'username' => 'self-user',
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'username' => 'self-user',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['username']);
    }

    public function test_cannot_create_challenge_when_one_user_has_active_battle(): void
    {
        $challenger = User::factory()->create();
        $target = User::factory()->create([
            'username' => 'already-in-battle',
        ]);
        $other = User::factory()->create();

        Battle::query()->create([
            'user_id' => $target->id,
            'challenger_id' => $other->id,
            'battle_code' => 'ACTIVE001',
            'status' => 'pending',
            'mode' => 'instant',
        ]);

        Sanctum::actingAs($challenger);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'username' => 'already-in-battle',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['duel']);
    }

    public function test_battle_alias_routes_are_not_exposed(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/battles/invite')
            ->assertNotFound();
    }

    public function test_current_returns_latest_active_battle_for_authenticated_user(): void
    {
        $user = User::factory()->create();
        $challenger = User::factory()->create();

        Battle::query()->create([
            'user_id' => $user->id,
            'challenger_id' => $challenger->id,
            'battle_code' => 'BATTLE01',
            'status' => 'pending',
            'mode' => 'instant',
        ]);

        $latestBattle = Battle::query()->create([
            'user_id' => $challenger->id,
            'challenger_id' => $user->id,
            'battle_code' => 'BATTLE02',
            'status' => 'ongoing',
            'mode' => 'instant',
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/duels/current');

        $response->assertOk()
            ->assertJsonPath('data.id', $latestBattle->id)
            ->assertJsonPath('data.status', 'ongoing');
    }

    public function test_challenged_user_can_accept_pending_battle(): void
    {
        [$battle, $target] = $this->createPendingBattle();
        Sanctum::actingAs($target);

        $response = $this->postJson("/api/v1/duels/{$battle->id}/accept");

        $response->assertOk()
            ->assertJsonPath('data.id', $battle->id)
            ->assertJsonPath('data.status', 'ready');

        $this->assertDatabaseHas('battles', [
            'id' => $battle->id,
            'status' => 'ready',
        ]);
        $this->assertNull($battle->fresh()->started_at);
    }

    public function test_participant_can_start_ready_duel(): void
    {
        [$battle, $target, $challenger] = $this->createPendingBattle();
        Sanctum::actingAs($target);
        $this->postJson("/api/v1/duels/{$battle->id}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');

        Sanctum::actingAs($challenger);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/start");

        $response->assertOk()
            ->assertJsonPath('data.status', 'ongoing');
        $this->assertNotNull($battle->fresh()?->started_at);
    }

    public function test_only_participants_can_start_ready_duel(): void
    {
        [$battle, $target] = $this->createPendingBattle();
        Sanctum::actingAs($target);
        $this->postJson("/api/v1/duels/{$battle->id}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');

        $outsider = User::factory()->create();
        Sanctum::actingAs($outsider);
        $this->postJson("/api/v1/duels/{$battle->id}/start")
            ->assertForbidden();
    }

    public function test_challenged_user_can_decline_pending_battle(): void
    {
        [$battle, $target] = $this->createPendingBattle();
        Sanctum::actingAs($target);

        $response = $this->postJson("/api/v1/duels/{$battle->id}/decline");

        $response->assertOk()
            ->assertJsonPath('data.id', $battle->id)
            ->assertJsonPath('data.status', 'declined');

        $this->assertDatabaseHas('battles', [
            'id' => $battle->id,
            'status' => 'declined',
        ]);
    }

    public function test_only_challenged_user_can_accept_or_decline(): void
    {
        [$battle] = $this->createPendingBattle();
        $outsider = User::factory()->create();
        Sanctum::actingAs($outsider);

        $this->postJson("/api/v1/duels/{$battle->id}/accept")
            ->assertForbidden();

        $this->postJson("/api/v1/duels/{$battle->id}/decline")
            ->assertForbidden();
    }

    public function test_participant_can_cancel_duel_within_grace_period(): void
    {
        [$battle, , $challenger] = $this->createOngoingBattle(withinGrace: true);

        Sanctum::actingAs($challenger);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/cancel");

        $response->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $battle = $battle->fresh();
        $this->assertNotNull($battle?->ended_at);
    }

    public function test_cannot_cancel_duel_after_grace_period(): void
    {
        [$battle, , $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_participant_can_mark_duel_ended_after_grace_period(): void
    {
        [$battle, , $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/end");

        $response->assertOk()
            ->assertJsonPath('data.status', 'finalizing')
            ->assertJsonPath('data.winner_user_id', null)
            ->assertJsonPath('data.loser_user_id', null)
            ->assertJsonPath('data.winner_validated', false)
            ->assertJsonPath('data.challenger_validated', false);
    }

    public function test_cannot_mark_duel_ended_within_grace_period(): void
    {
        [$battle, , $challenger] = $this->createOngoingBattle(withinGrace: true);

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_cannot_mark_duel_ended_at_149_seconds_after_start(): void
    {
        [$battle, , $challenger] = $this->createOngoingBattle(withinGrace: true);
        $battle->started_at = now()->subSeconds(149);
        $battle->save();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_can_mark_duel_ended_at_150_seconds_after_start(): void
    {
        [$battle, , $challenger] = $this->createOngoingBattle(withinGrace: true);
        $battle->started_at = now()->subSeconds(150);
        $battle->save();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');
    }

    public function test_cannot_submit_result_within_grace_period(): void
    {
        [$battle, , $challenger] = $this->createOngoingBattle(withinGrace: true);

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_participant_can_report_duel_and_it_moves_to_reported(): void
    {
        [$battle, $target, $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        Sanctum::actingAs($challenger);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/report", [
            'message' => 'Opponent and I cannot agree on the result.',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'reported');

        $this->assertDatabaseHas('incident_reports', [
            'source_type' => 'battle',
            'source_id' => $battle->id,
            'reporter_user_id' => $challenger->id,
            'reported_user_id' => $target->id,
            'category' => 'duel_dispute',
        ]);
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $target->id,
            'type' => IncidentReportSubmittedNotification::class,
        ]);
    }

    public function test_duel_moves_to_finalizing_after_first_result_submission(): void
    {
        [$battle, $target, $challenger] = $this->createOngoingBattle();
        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        $response = $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.id', $battle->id)
            ->assertJsonPath('data.status', 'finalizing')
            ->assertJsonPath('data.winner_user_id', $challenger->id)
            ->assertJsonPath('data.loser_user_id', $target->id)
            ->assertJsonPath('data.winner_validated', false)
            ->assertJsonPath('data.challenger_validated', true);
    }

    public function test_duel_moves_to_game_over_after_both_players_submit_matching_result(): void
    {
        [$battle, $target, $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ])->assertOk();

        Sanctum::actingAs($target);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'loss',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'game_over')
            ->assertJsonPath('data.winner_user_id', $challenger->id)
            ->assertJsonPath('data.loser_user_id', $target->id)
            ->assertJsonPath('data.winner_validated', true)
            ->assertJsonPath('data.challenger_validated', true);

        $battle = $battle->fresh();
        $this->assertNotNull($battle?->ended_at);

        $this->assertDatabaseHas('ranking_types', [
            'code' => 'duel_ranking',
        ]);
        $this->assertDatabaseCount('ranking_history', 2);
        $this->assertDatabaseCount('ranking_scores', 2);
    }

    public function test_conflicting_duel_result_resets_submission_state(): void
    {
        [$battle, $target, $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ])->assertOk();

        Sanctum::actingAs($target);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['result']);

        $this->assertDatabaseHas('battles', [
            'id' => $battle->id,
            'status' => 'ongoing',
            'winner_user_id' => null,
            'loser_user_id' => null,
            'winner_validated' => false,
            'challenger_validated' => false,
        ]);
    }

    public function test_only_duel_participants_can_submit_result(): void
    {
        [$battle, , $challenger] = $this->createOngoingBattle();
        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        $outsider = User::factory()->create();

        Sanctum::actingAs($outsider);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ])->assertForbidden();
    }

    public function test_submitting_result_on_finished_duel_is_idempotent(): void
    {
        [$battle, $target, $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ])->assertOk();

        Sanctum::actingAs($target);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'loss',
        ])->assertOk();

        $this->assertDatabaseCount('ranking_history', 2);

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ])->assertOk()
            ->assertJsonPath('data.status', 'game_over');

        $this->assertDatabaseCount('ranking_history', 2);
    }

    public function test_participant_can_view_duel_history_with_result_and_points_delta(): void
    {
        [$battle, $target, $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ])->assertOk();

        Sanctum::actingAs($target);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'loss',
        ])->assertOk();

        Sanctum::actingAs($challenger);
        $response = $this->getJson('/api/v1/duels/history');

        $response->assertOk()
            ->assertJsonPath('data.0.id', $battle->id)
            ->assertJsonPath('data.0.result', 'win')
            ->assertJsonPath('data.0.status', 'game_over')
            ->assertJsonPath('data.0.opponent.id', $target->id);

        $this->assertNotNull($response->json('data.0.points_delta'));
    }

    public function test_admin_and_moderator_cannot_use_player_battle_flow(): void
    {
        $admin = User::factory()->create();
        $moderator = User::factory()->create();
        Role::findOrCreate('admin', 'sanctum');
        Role::findOrCreate('moderator', 'sanctum');

        $admin->assignRole('admin');
        $moderator->assignRole('moderator');

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/duels/invite')
            ->assertForbidden();

        Sanctum::actingAs($moderator);
        $this->getJson('/api/v1/duels/invite')
            ->assertForbidden();
    }

    /**
     * @return array{Battle, User, User}
     */
    private function createPendingBattle(): array
    {
        $challenger = User::factory()->create();
        $target = User::factory()->create();

        $battle = Battle::query()->create([
            'user_id' => $target->id,
            'challenger_id' => $challenger->id,
            'battle_code' => 'PENDING1',
            'status' => 'pending',
            'mode' => 'instant',
        ]);

        return [$battle, $target, $challenger];
    }

    /**
     * @return array{Battle, User, User}
     */
    private function createOngoingBattle(bool $withinGrace = false): array
    {
        [$battle, $target, $challenger] = $this->createPendingBattle();

        $battle->status = 'ongoing';
        $battle->started_at = $withinGrace ? now() : now()->subMinutes(3);
        $battle->save();

        return [$battle, $target, $challenger];
    }
}
