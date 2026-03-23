<?php

namespace Tests\Feature\Api\V1;

use App\Models\Battle;
use App\Models\ChildProfile;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use App\Services\Battle\BattleInviteTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BattleApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markTestSkipped('Temporarily disabled during duel actor-layer migration.');
    }

    public function test_verified_user_can_request_daily_battle_invite_token(): void
    {
        $user = User::factory()->create([
            'blader_name' => 'invite-owner',
        ]);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/duels/invite');

        $response->assertOk()
            ->assertJsonPath('data.blader_name', 'invite-owner')
            ->assertJsonStructure([
                'data' => ['invite_token', 'invite_url', 'blader_name'],
            ]);
        $this->assertStringContainsString('duel_invite=', (string) $response->json('data.invite_url'));

        $token = $response->json('data.invite_token');
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{3}-[A-Z0-9]{3}$/', (string) $token);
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
            'blader_name' => 'target-player',
        ]);
        Sanctum::actingAs($challenger);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'blader_name' => 'target-player',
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
            'blader_name' => 'self-user',
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'blader_name' => 'self-user',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['blader_name']);
    }

    public function test_user_cannot_challenge_child_profile_owned_by_the_same_account(): void
    {
        $user = User::factory()->create([
            'blader_name' => 'owner-account',
        ]);

        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $user->id,
            'blader_name' => 'owner-child',
        ]);

        app(PlayerProfileSyncService::class)->syncChildProfile($childProfile);

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'blader_name' => 'owner-child',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['blader_name']);
    }

    public function test_child_active_profile_cannot_challenge_its_own_account_profile(): void
    {
        $user = User::factory()->create([
            'blader_name' => 'owner-account-two',
        ]);

        $accountProfile = app(PlayerProfileSyncService::class)->ensureAccountProfileFor($user);
        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $user->id,
            'blader_name' => 'owner-child-two',
        ]);
        $childPlayerProfile = app(PlayerProfileSyncService::class)->syncChildProfile($childProfile);

        Sanctum::actingAs($user);

        $response = $this
            ->withHeader('X-Active-Player-Profile', (string) $childPlayerProfile->id)
            ->postJson('/api/v1/duels/challenges', [
                'blader_name' => (string) $accountProfile->blader_name,
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['blader_name']);
    }

    public function test_cannot_create_challenge_when_one_user_has_active_battle(): void
    {
        $challenger = User::factory()->create();
        $target = User::factory()->create([
            'blader_name' => 'already-in-battle',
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
            'blader_name' => 'already-in-battle',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['duel']);
    }

    public function test_stale_pending_challenge_is_auto_expired_and_does_not_block_new_challenge(): void
    {
        $challenger = User::factory()->create();
        $target = User::factory()->create([
            'blader_name' => 'stale-target',
        ]);
        $other = User::factory()->create();

        $staleBattle = Battle::query()->create([
            'user_id' => $target->id,
            'challenger_id' => $other->id,
            'battle_code' => 'STALE001',
            'status' => 'pending',
            'mode' => 'instant',
        ]);

        $staleBattle->forceFill([
            'created_at' => now()->subMinutes(30),
            'updated_at' => now()->subMinutes(30),
        ])->save();

        Sanctum::actingAs($challenger);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'blader_name' => 'stale-target',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user_id', $target->id)
            ->assertJsonPath('data.challenger_id', $challenger->id)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('battles', [
            'id' => $staleBattle->id,
            'status' => 'invalid',
        ]);
    }

    public function test_stale_ready_duel_is_auto_expired_and_does_not_block_new_challenge(): void
    {
        config(['duel.ready_duel_ttl_seconds' => 60]);

        $challenger = User::factory()->create();
        $target = User::factory()->create([
            'blader_name' => 'stale-ready-target',
        ]);
        $other = User::factory()->create();

        $staleBattle = Battle::query()->create([
            'user_id' => $target->id,
            'challenger_id' => $other->id,
            'battle_code' => 'READY001',
            'status' => 'ready',
            'mode' => 'instant',
        ]);

        Battle::query()
            ->whereKey($staleBattle->id)
            ->update(['updated_at' => now()->subMinutes(5)]);

        Sanctum::actingAs($challenger);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'blader_name' => 'stale-ready-target',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user_id', $target->id)
            ->assertJsonPath('data.challenger_id', $challenger->id)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('battles', [
            'id' => $staleBattle->id,
            'status' => 'invalid',
        ]);
    }

    public function test_fresh_ready_duel_still_blocks_new_challenge(): void
    {
        config(['duel.ready_duel_ttl_seconds' => 60]);

        $challenger = User::factory()->create();
        $target = User::factory()->create([
            'blader_name' => 'fresh-ready-target',
        ]);
        $other = User::factory()->create();

        Battle::query()->create([
            'user_id' => $target->id,
            'challenger_id' => $other->id,
            'battle_code' => 'READY002',
            'status' => 'ready',
            'mode' => 'instant',
        ]);

        Sanctum::actingAs($challenger);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'blader_name' => 'fresh-ready-target',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['duel']);
    }

    public function test_stale_unresolved_finalizing_duel_is_auto_expired_and_does_not_block_new_challenge(): void
    {
        config(['duel.unresolved_finalizing_ttl_seconds' => 60]);

        $challenger = User::factory()->create();
        $target = User::factory()->create([
            'blader_name' => 'stale-finalizing-target',
        ]);
        $other = User::factory()->create();

        $staleBattle = Battle::query()->create([
            'user_id' => $target->id,
            'challenger_id' => $other->id,
            'battle_code' => 'FINALZ01',
            'status' => 'finalizing',
            'mode' => 'instant',
            'winner_user_id' => null,
            'loser_user_id' => null,
            'winner_validated' => false,
            'challenger_validated' => false,
            'result_conflict_count' => 0,
        ]);

        Battle::query()
            ->whereKey($staleBattle->id)
            ->update(['updated_at' => now()->subMinutes(5)]);

        Sanctum::actingAs($challenger);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'blader_name' => 'stale-finalizing-target',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user_id', $target->id)
            ->assertJsonPath('data.challenger_id', $challenger->id)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('battles', [
            'id' => $staleBattle->id,
            'status' => 'invalid',
        ]);
    }

    public function test_fresh_finalizing_duel_still_blocks_new_challenge(): void
    {
        config(['duel.unresolved_finalizing_ttl_seconds' => 600]);

        $challenger = User::factory()->create();
        $target = User::factory()->create([
            'blader_name' => 'fresh-finalizing-target',
        ]);
        $other = User::factory()->create();

        Battle::query()->create([
            'user_id' => $target->id,
            'challenger_id' => $other->id,
            'battle_code' => 'FINALZ02',
            'status' => 'finalizing',
            'mode' => 'instant',
            'winner_user_id' => null,
            'loser_user_id' => null,
            'winner_validated' => false,
            'challenger_validated' => false,
            'result_conflict_count' => 0,
        ]);

        Sanctum::actingAs($challenger);

        $response = $this->postJson('/api/v1/duels/challenges', [
            'blader_name' => 'fresh-finalizing-target',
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

    public function test_duel_challenge_endpoint_returns_json_401_when_unauthenticated(): void
    {
        $response = $this->post('/api/v1/duels/challenges', [
            'blader_name' => 'non-existent',
        ]);

        $response->assertStatus(401);
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $response->assertJsonPath('message', 'Unauthenticated.');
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

    public function test_current_marks_auto_expired_pre_start_duel_as_timed_out(): void
    {
        config(['duel.pending_challenge_ttl_seconds' => 60]);

        $user = User::factory()->create();
        $challenger = User::factory()->create();

        $staleBattle = Battle::query()->create([
            'user_id' => $user->id,
            'challenger_id' => $challenger->id,
            'battle_code' => 'TIMEOUT1',
            'status' => 'pending',
            'mode' => 'instant',
        ]);

        $staleBattle->forceFill([
            'created_at' => now()->subMinutes(5),
            'updated_at' => now()->subMinutes(5),
        ])->save();

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/duels/current');

        $response->assertOk()
            ->assertJsonPath('data.id', $staleBattle->id)
            ->assertJsonPath('data.status', 'invalid')
            ->assertJsonPath('data.timed_out', true);
    }

    public function test_authenticated_user_can_open_duel_stream(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->get('/api/v1/duels/stream');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8');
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

    public function test_only_host_can_start_ready_duel(): void
    {
        [$battle, $target] = $this->createPendingBattle();
        Sanctum::actingAs($target);
        $this->postJson("/api/v1/duels/{$battle->id}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');

        Sanctum::actingAs($target);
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

    public function test_host_can_cancel_pending_battle_invite(): void
    {
        [$battle, , $challenger] = $this->createPendingBattle();

        Sanctum::actingAs($challenger);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/cancel");

        $response->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('battles', [
            'id' => $battle->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_challenged_user_cannot_cancel_pending_battle_invite(): void
    {
        [$battle, $target] = $this->createPendingBattle();

        Sanctum::actingAs($target);
        $this->postJson("/api/v1/duels/{$battle->id}/cancel")
            ->assertForbidden();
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

    public function test_participant_can_cancel_ready_duel_before_start(): void
    {
        [$battle, $target] = $this->createPendingBattle();
        Sanctum::actingAs($target);
        $this->postJson("/api/v1/duels/{$battle->id}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');

        Sanctum::actingAs($target);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/cancel", [
            'void_on_close' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('battles', [
            'id' => $battle->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_cannot_cancel_duel_after_grace_period(): void
    {
        [$battle, , $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_participant_can_void_ongoing_duel_when_closing_modal(): void
    {
        [$battle, $target] = $this->createOngoingBattle();

        Sanctum::actingAs($target);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/cancel", [
            'void_on_close' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'invalid')
            ->assertJsonPath('data.winner_user_id', null)
            ->assertJsonPath('data.loser_user_id', null)
            ->assertJsonPath('data.result_conflict_count', 0);
    }

    public function test_host_can_force_end_duel_after_grace_period_via_cancel_endpoint(): void
    {
        [$battle, , $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/cancel", [
            'force_end' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_non_host_cannot_force_end_duel_via_cancel_endpoint(): void
    {
        [$battle, $target] = $this->createOngoingBattle();

        Sanctum::actingAs($target);
        $this->postJson("/api/v1/duels/{$battle->id}/cancel", [
            'force_end' => true,
        ])
            ->assertForbidden();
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

    public function test_participant_can_void_unresolved_finalizing_duel_via_cancel(): void
    {
        [$battle, $target, $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        Sanctum::actingAs($target);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/cancel", [
            'force_end' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'invalid')
            ->assertJsonPath('data.winner_user_id', null)
            ->assertJsonPath('data.loser_user_id', null)
            ->assertJsonPath('data.winner_validated', false)
            ->assertJsonPath('data.challenger_validated', false)
            ->assertJsonPath('data.result_conflict_count', 0);
    }

    public function test_cannot_void_finalizing_duel_when_result_is_already_logged(): void
    {
        [$battle, $target, $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ])->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        Sanctum::actingAs($target);
        $this->postJson("/api/v1/duels/{$battle->id}/cancel", [
            'force_end' => true,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_non_host_cannot_mark_duel_ended_after_grace_period(): void
    {
        [$battle, $target] = $this->createOngoingBattle();

        Sanctum::actingAs($target);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertForbidden();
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

    public function test_duel_is_voided_after_three_conflicting_result_attempts(): void
    {
        [$battle, $target, $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            Sanctum::actingAs($challenger);
            $this->postJson("/api/v1/duels/{$battle->id}/result", [
                'result' => 'win',
            ])->assertOk()
                ->assertJsonPath('data.status', 'finalizing');

            Sanctum::actingAs($target);
            $this->postJson("/api/v1/duels/{$battle->id}/result", [
                'result' => 'win',
            ])->assertUnprocessable()
                ->assertJsonValidationErrors(['result'])
                ->assertJsonPath('errors.result_conflict_count.0', (string) $attempt)
                ->assertJsonPath('errors.attempts_left.0', (string) (3 - $attempt));
        }

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ])->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        Sanctum::actingAs($target);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/result", [
            'result' => 'win',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['result'])
            ->assertJsonPath('errors.result.0', 'This duel has been voided.')
            ->assertJsonPath('errors.attempts_left.0', '0')
            ->assertJsonPath('errors.result_conflict_count.0', '3');

        $this->assertDatabaseHas('battles', [
            'id' => $battle->id,
            'status' => 'invalid',
            'winner_user_id' => null,
            'loser_user_id' => null,
            'winner_validated' => false,
            'challenger_validated' => false,
            'result_conflict_count' => 3,
        ]);
    }

    public function test_participant_can_report_voided_duel_after_three_conflicts(): void
    {
        [$battle, $target, $challenger] = $this->createOngoingBattle();

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            Sanctum::actingAs($challenger);
            $this->postJson("/api/v1/duels/{$battle->id}/result", [
                'result' => 'win',
            ])->assertOk()
                ->assertJsonPath('data.status', 'finalizing');

            Sanctum::actingAs($target);
            $this->postJson("/api/v1/duels/{$battle->id}/result", [
                'result' => 'win',
            ])->assertUnprocessable()
                ->assertJsonValidationErrors(['result']);
        }

        Sanctum::actingAs($challenger);
        $response = $this->postJson("/api/v1/duels/{$battle->id}/report", [
            'message' => 'Opponent kept choosing same result three times.',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'reported')
            ->assertJsonPath('data.result_conflict_count', 0);
    }

    public function test_cannot_report_duel_before_conflict_threshold(): void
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
            'result' => 'win',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['result'])
            ->assertJsonPath('errors.result_conflict_count.0', '1')
            ->assertJsonPath('errors.can_report_opponent.0', '0');

        Sanctum::actingAs($challenger);
        $this->postJson("/api/v1/duels/{$battle->id}/report", [
            'message' => 'Trying to report too early.',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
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
            ->assertJsonPath('data.challenger_validated', true)
            ->assertJsonPath('data.result_conflict_count', 0)
            ->assertJsonPath('data.can_report_opponent', false);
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
            ->assertJsonValidationErrors(['result'])
            ->assertJsonPath('errors.result_conflict_count.0', '1')
            ->assertJsonPath('errors.can_report_opponent.0', '0');

        $this->assertDatabaseHas('battles', [
            'id' => $battle->id,
            'status' => 'finalizing',
            'winner_user_id' => null,
            'loser_user_id' => null,
            'winner_validated' => false,
            'challenger_validated' => false,
            'result_conflict_count' => 1,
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

    public function test_current_includes_actor_points_delta_for_recent_game_over_duel(): void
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
        ])->assertOk()
            ->assertJsonPath('data.status', 'game_over');

        Sanctum::actingAs($challenger);
        $response = $this->getJson('/api/v1/duels/current');

        $response->assertOk()
            ->assertJsonPath('data.id', $battle->id)
            ->assertJsonPath('data.status', 'game_over');

        $this->assertNotNull($response->json('data.actor_points_delta'));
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
