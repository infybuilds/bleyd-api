<?php

namespace Tests\Feature\Api\V1;

use App\Models\Battle;
use App\Models\IncidentReport;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BattleReportScopingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_reported_user_can_still_request_and_start_unrelated_duels(): void
    {
        [$reportedUser, $reportedProfile] = $this->createUserWithProfile([
            'blader_name' => 'reported-blader',
        ]);
        [$reporterUser, $reporterProfile] = $this->createUserWithProfile([
            'blader_name' => 'reporter-blader',
        ]);
        [, $freshTargetProfile] = $this->createUserWithProfile([
            'blader_name' => 'fresh-target',
        ]);

        $reportedBattle = Battle::query()->create([
            'user_id' => $reportedUser->id,
            'player_profile_id' => $reportedProfile->id,
            'challenger_id' => $reporterUser->id,
            'challenger_profile_id' => $reporterProfile->id,
            'battle_code' => 'REPORTD1',
            'status' => 'reported',
            'mode' => 'instant',
            'started_at' => now()->subMinutes(15),
            'ended_at' => now()->subMinutes(10),
            'updated_at' => now(),
        ]);

        IncidentReport::query()->create([
            'reporter_user_id' => $reporterUser->id,
            'reported_user_id' => $reportedUser->id,
            'source_type' => 'battle',
            'source_id' => $reportedBattle->id,
            'category' => 'duel_dispute',
            'status' => 'open',
            'severity' => 'medium',
            'details' => 'Disputed duel result.',
        ]);

        Sanctum::actingAs($reportedUser);

        $this->getJson('/api/v1/duels/current')
            ->assertOk()
            ->assertJsonPath('has_open_report', false)
            ->assertJsonPath('open_report_id', null)
            ->assertJsonPath('data.id', $reportedBattle->id)
            ->assertJsonPath('data.status', 'reported');

        $this->getJson('/api/v1/duels/invite')
            ->assertOk()
            ->assertJsonPath('data.blader_name', 'reported-blader');

        $this->postJson('/api/v1/duels/challenges', [
            'blader_name' => $freshTargetProfile->blader_name,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.challenger_id', $reportedProfile->id)
            ->assertJsonPath('data.user_id', $freshTargetProfile->id);
    }

    public function test_duel_history_includes_duration_seconds_for_completed_duels(): void
    {
        [$challengerUser, $challengerProfile] = $this->createUserWithProfile([
            'blader_name' => 'history-challenger',
        ]);
        [$targetUser, $targetProfile] = $this->createUserWithProfile([
            'blader_name' => 'history-target',
        ]);

        $battle = Battle::query()->create([
            'user_id' => $targetUser->id,
            'player_profile_id' => $targetProfile->id,
            'challenger_id' => $challengerUser->id,
            'challenger_profile_id' => $challengerProfile->id,
            'winner_user_id' => $challengerUser->id,
            'winner_profile_id' => $challengerProfile->id,
            'loser_user_id' => $targetUser->id,
            'loser_profile_id' => $targetProfile->id,
            'battle_code' => 'HISTORY1',
            'status' => 'game_over',
            'mode' => 'instant',
            'started_at' => now()->subMinutes(12),
            'ended_at' => now()->subMinutes(5),
        ]);

        Sanctum::actingAs($challengerUser);

        $this->withHeader('X-Active-Player-Profile', (string) $challengerProfile->id)
            ->getJson('/api/v1/duels/history')
            ->assertOk()
            ->assertJsonPath('data.0.id', $battle->id)
            ->assertJsonPath('data.0.result', 'win')
            ->assertJsonPath('data.0.opponent.id', $targetProfile->id)
            ->assertJsonPath('data.0.duration_seconds', 420);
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
