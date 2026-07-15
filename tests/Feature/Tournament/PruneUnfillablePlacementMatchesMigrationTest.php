<?php

namespace Tests\Feature\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PruneUnfillablePlacementMatchesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_prunes_only_unfillable_placement_matches_on_finished_tournaments(): void
    {
        $organizer = User::factory()->create();

        $completed = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Completed Cup',
            'status' => 'completed',
        ]);

        $ongoing = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Ongoing Cup',
            'status' => 'ongoing',
        ]);

        $playerA = $this->player($completed);
        $playerB = $this->player($completed);

        // Unfillable: participant-less pending placement match on a finished tournament.
        $stuck = TournamentMatch::query()->create([
            'tournament_id' => $completed->id,
            'placement_match_for' => 7,
            'status' => 'pending',
        ]);

        // Legit: a filled, completed placement match.
        $filled = TournamentMatch::query()->create([
            'tournament_id' => $completed->id,
            'placement_match_for' => 3,
            'participant1_id' => $playerA->id,
            'participant2_id' => $playerB->id,
            'status' => 'completed',
        ]);

        // Legit: half-filled placement match (one real participant) — not both null.
        $halfFilled = TournamentMatch::query()->create([
            'tournament_id' => $completed->id,
            'placement_match_for' => 5,
            'participant1_id' => $playerA->id,
            'status' => 'pending',
        ]);

        // Live tournament: a participant-less placement match may still receive losers.
        $ongoingStuck = TournamentMatch::query()->create([
            'tournament_id' => $ongoing->id,
            'placement_match_for' => 7,
            'status' => 'pending',
        ]);

        // Not a placement match: an ordinary empty pending match must be left alone.
        $ordinary = TournamentMatch::query()->create([
            'tournament_id' => $completed->id,
            'status' => 'pending',
        ]);

        $migration = require database_path('migrations/2026_07_15_004201_prune_unfillable_placement_matches.php');
        $migration->up();

        $this->assertDatabaseMissing('tournament_matches', ['id' => $stuck->id]);
        $this->assertDatabaseHas('tournament_matches', ['id' => $filled->id]);
        $this->assertDatabaseHas('tournament_matches', ['id' => $halfFilled->id]);
        $this->assertDatabaseHas('tournament_matches', ['id' => $ongoingStuck->id]);
        $this->assertDatabaseHas('tournament_matches', ['id' => $ordinary->id]);
    }

    private function player(Tournament $tournament): TournamentPlayer
    {
        return TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
    }
}
