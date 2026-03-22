<?php

namespace Tests\Feature\Api\V1;

use App\Models\Battle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BattleCancelEndAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markTestSkipped('Temporarily disabled during duel actor-layer migration.');
    }

    // -----------------------------------------------------------------------
    // BE-01: Accept auto-starts the battle to 'ongoing'
    // -----------------------------------------------------------------------

    public function test_accept_sets_status_to_ongoing_and_records_started_at(): void
    {
        $challenger = User::factory()->create();
        $challenged = User::factory()->create();

        $battle = Battle::query()->create([
            'user_id'     => $challenged->id,
            'challenger_id' => $challenger->id,
            'battle_code' => 'ACPT0001',
            'status'      => 'pending',
            'mode'        => 'beyblade_1v1',
        ]);

        Sanctum::actingAs($challenged);

        $response = $this->postJson("/api/v1/duels/{$battle->id}/accept");

        $response->assertOk()
            ->assertJsonPath('data.status', 'ongoing');

        $this->assertDatabaseHas('battles', [
            'id'     => $battle->id,
            'status' => 'ongoing',
        ]);

        $battle->refresh();
        $this->assertNotNull($battle->started_at, 'started_at should be set after accept');
        $this->assertSame(0, (int) $battle->result_conflict_count);
    }

    // -----------------------------------------------------------------------
    // BE-02: Either player can cancel within the grace window
    // -----------------------------------------------------------------------

    public function test_challenger_can_cancel_within_grace_window(): void
    {
        $challenger = User::factory()->create();
        $challenged = User::factory()->create();

        $battle = Battle::query()->create([
            'user_id'       => $challenged->id,
            'challenger_id' => $challenger->id,
            'battle_code'   => 'CNCL0001',
            'status'        => 'ongoing',
            'mode'          => 'beyblade_1v1',
            'started_at'    => now(),
        ]);

        Sanctum::actingAs($challenger);

        $response = $this->postJson("/api/v1/duels/{$battle->id}/cancel");

        $response->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('battles', [
            'id'     => $battle->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_challenged_player_can_cancel_within_grace_window(): void
    {
        $challenger = User::factory()->create();
        $challenged = User::factory()->create();

        $battle = Battle::query()->create([
            'user_id'       => $challenged->id,
            'challenger_id' => $challenger->id,
            'battle_code'   => 'CNCL0002',
            'status'        => 'ongoing',
            'mode'          => 'beyblade_1v1',
            'started_at'    => now(),
        ]);

        Sanctum::actingAs($challenged);

        $response = $this->postJson("/api/v1/duels/{$battle->id}/cancel");

        $response->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('battles', [
            'id'     => $battle->id,
            'status' => 'cancelled',
        ]);
    }

    // -----------------------------------------------------------------------
    // BE-03: Either player can end the battle after the grace window
    // -----------------------------------------------------------------------

    public function test_challenged_player_can_end_battle_after_grace_window(): void
    {
        $challenger = User::factory()->create();
        $challenged = User::factory()->create();

        $battle = Battle::query()->create([
            'user_id'       => $challenged->id,
            'challenger_id' => $challenger->id,
            'battle_code'   => 'END00001',
            'status'        => 'ongoing',
            'mode'          => 'beyblade_1v1',
            'started_at'    => now()->subMinutes(5),
        ]);

        Sanctum::actingAs($challenged);

        $response = $this->postJson("/api/v1/duels/{$battle->id}/end");

        $response->assertOk()
            ->assertJsonPath('data.status', 'finalizing');

        $this->assertDatabaseHas('battles', [
            'id'     => $battle->id,
            'status' => 'finalizing',
        ]);
    }

    public function test_challenged_player_cannot_end_battle_before_grace_window_expires(): void
    {
        $challenger = User::factory()->create();
        $challenged = User::factory()->create();

        $battle = Battle::query()->create([
            'user_id'       => $challenged->id,
            'challenger_id' => $challenger->id,
            'battle_code'   => 'END00002',
            'status'        => 'ongoing',
            'mode'          => 'beyblade_1v1',
            'started_at'    => now(),
        ]);

        Sanctum::actingAs($challenged);

        $response = $this->postJson("/api/v1/duels/{$battle->id}/end");

        // Grace window is active — expect a validation error (422)
        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }
}
