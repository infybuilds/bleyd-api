<?php

namespace Tests\Feature\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentRegistration;

class TournamentCheckInEligibilityTest extends TournamentFlowTestCase
{
    public function test_unchecked_active_player_is_excluded_when_check_in_is_required(): void
    {
        $tournament = $this->createCheckInTournament('single_elimination');
        $organizer = $tournament->organizerUser;
        $players = $this->registerPlayers($tournament, $this->createPlayers(3), $organizer);

        $this->checkInPlayers($tournament, [$players[0], $players[1]], $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        $participantIds = $this->participantIdsFor($tournament);

        $this->assertContains($players[0]->id, $participantIds);
        $this->assertContains($players[1]->id, $participantIds);
        $this->assertNotContains($players[2]->id, $participantIds);
        $this->assertDatabaseHas('tournament_players', [
            'id' => $players[2]->id,
            'status' => 'active',
            'checked_in_at' => null,
        ]);
    }

    public function test_swiss_round_uses_only_checked_in_players_when_check_in_is_required(): void
    {
        $tournament = $this->createCheckInTournament('swiss');
        $organizer = $tournament->organizerUser;
        $players = $this->registerPlayers($tournament, $this->createPlayers(3), $organizer);

        $this->checkInPlayers($tournament, [$players[0], $players[1]], $organizer);
        $this->closeRegistration($tournament, $organizer);
        $this->startTournament($tournament, $organizer);

        $this->assertEqualsCanonicalizing(
            [$players[0]->id, $players[1]->id],
            $this->participantIdsFor($tournament)
        );
    }

    private function createCheckInTournament(string $format): Tournament
    {
        $organizer = $this->createOrganizerWithGrant();
        $tournament = $this->createTournament($organizer, $format);

        TournamentRegistration::query()->updateOrCreate(
            ['tournament_id' => $tournament->id],
            [
                'registration_type' => 'open_signup',
                'require_check_in' => true,
                'check_in_admin_only' => false,
            ]
        );

        $this->openRegistration($tournament, $organizer);

        return $tournament->fresh(['organizerUser', 'registration']);
    }

    /**
     * @return array<int, int>
     */
    private function participantIdsFor(Tournament $tournament): array
    {
        return TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->get(['participant1_id', 'participant2_id'])
            ->flatMap(fn (TournamentMatch $match): array => [
                $match->participant1_id,
                $match->participant2_id,
            ])
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
