<?php

namespace Tests\Feature\Models;

use App\Models\Battle;
use App\Models\City;
use App\Models\IncidentReport;
use App\Models\IncidentReportComment;
use App\Models\Province;
use App\Models\RankingBoard;
use App\Models\RankingHistory;
use App\Models\RankingScore;
use App\Models\RankingType;
use App\Models\Region;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentDoubleElimSetting;
use App\Models\TournamentDoubleStageSetting;
use App\Models\TournamentFormat;
use App\Models\TournamentGroup;
use App\Models\TournamentGroupMember;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\TournamentResult;
use App\Models\TournamentRound;
use App\Models\TournamentRoundRobinSetting;
use App\Models\TournamentStation;
use App\Models\TournamentSwissSetting;
use App\Models\TournamentType;
use App\Models\User;
use App\Models\UserAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModelRelationshipSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_address_primary_key_and_location_relations_work(): void
    {
        $user = User::factory()->create();
        $region = Region::query()->create(['name' => 'Region A', 'country_code' => 'PH']);
        $province = Province::query()->create(['name' => 'Province A', 'region_id' => $region->id]);
        $city = City::query()->create([
            'name' => 'City A',
            'region_id' => $region->id,
            'province_id' => $province->id,
        ]);

        $address = UserAddress::query()->create([
            'user_id' => $user->id,
            'region_id' => $region->id,
            'province_id' => $province->id,
            'city_id' => $city->id,
        ]);

        $this->assertSame('user_id', $address->getKeyName());
        $this->assertFalse($address->getIncrementing());
        $this->assertSame($address->user_id, $user->address?->user_id);
        $this->assertSame($region->id, $address->region?->id);
        $this->assertSame($province->id, $address->province?->id);
        $this->assertSame($city->id, $address->city?->id);
    }

    public function test_tournament_domain_relations_smoke_test(): void
    {
        $organizer = User::factory()->create();
        $participantUser = User::factory()->create();

        $region = Region::query()->create(['name' => 'Region B', 'country_code' => 'PH']);
        $province = Province::query()->create(['name' => 'Province B', 'region_id' => $region->id]);
        $city = City::query()->create([
            'name' => 'City B',
            'region_id' => $region->id,
            'province_id' => $province->id,
        ]);

        $category = TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active']);
        $type = TournamentType::query()->create(['name' => 'Official']);
        $format = TournamentFormat::query()->create(['name' => 'Swiss']);

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'category_id' => $category->id,
            'type_id' => $type->id,
            'format_id' => $format->id,
            'title' => 'Smoke Tournament',
            'status' => 'draft',
            'region_id' => $region->id,
            'province_id' => $province->id,
            'city_id' => $city->id,
        ]);

        TournamentRegistration::query()->create([
            'tournament_id' => $tournament->id,
            'registration_type' => 'manual',
            'fee_type' => 'free',
        ]);

        $player = TournamentPlayer::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => $participantUser->id,
            'category_id' => $category->id,
            'status' => 'active',
            'checked_in_by' => $organizer->id,
        ]);

        $group = TournamentGroup::query()->create([
            'tournament_id' => $tournament->id,
            'name' => 'Group 1',
        ]);

        $player->update(['group_id' => $group->id]);

        TournamentGroupMember::query()->create([
            'group_id' => $group->id,
            'player_id' => $player->id,
        ]);

        $round = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => 1,
            'bracket' => 'upper',
        ]);

        $station = TournamentStation::query()->create([
            'tournament_id' => $tournament->id,
            'name' => 'Station 1',
            'is_active' => true,
        ]);

        $nextMatch = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round->id,
            'status' => 'pending',
        ]);

        $match = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'round_id' => $round->id,
            'station_id' => $station->id,
            'participant1_id' => $player->id,
            'winner_player_id' => $player->id,
            'next_match_id' => $nextMatch->id,
            'status' => 'completed',
        ]);

        TournamentResult::query()->create([
            'tournament_id' => $tournament->id,
            'participant_id' => $player->id,
            'placement' => 1,
        ]);

        TournamentSwissSetting::query()->create([
            'tournament_id' => $tournament->id,
        ]);

        TournamentRoundRobinSetting::query()->create([
            'tournament_id' => $tournament->id,
        ]);

        TournamentDoubleElimSetting::query()->create([
            'tournament_id' => $tournament->id,
        ]);

        TournamentDoubleStageSetting::query()->create([
            'tournament_id' => $tournament->id,
            'group_stage_format_id' => $format->id,
        ]);

        $tournament->update(['winner_player_id' => $player->id]);

        $this->assertSame($organizer->id, $tournament->organizerUser?->id);
        $this->assertSame($category->id, $tournament->category?->id);
        $this->assertSame($type->id, $tournament->type?->id);
        $this->assertSame($format->id, $tournament->format?->id);
        $this->assertSame($player->id, $tournament->winnerPlayer?->id);
        $this->assertCount(1, $tournament->players);
        $this->assertCount(1, $group->players);
        $this->assertSame($nextMatch->id, $match->nextMatch?->id);
        $this->assertSame($round->id, $match->round?->id);
        $this->assertSame($station->id, $match->station?->id);
        $this->assertTrue($tournament->registration()->exists());
        $this->assertTrue($tournament->swissSettings()->exists());
        $this->assertTrue($tournament->roundRobinSettings()->exists());
        $this->assertTrue($tournament->doubleElimSettings()->exists());
        $this->assertTrue($tournament->doubleStageSettings()->exists());
    }

    public function test_incident_and_battle_relations_work(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $battle = Battle::query()->create([
            'user_id' => $userA->id,
            'challenger_id' => $userB->id,
            'winner_user_id' => $userA->id,
            'loser_user_id' => $userB->id,
            'status' => 'game_over',
        ]);

        $incident = IncidentReport::query()->create([
            'reporter_user_id' => $userA->id,
            'reported_user_id' => $userB->id,
            'source_type' => 'battle',
            'source_id' => $battle->id,
            'category' => 'other',
            'status' => 'open',
            'severity' => 'medium',
        ]);

        $comment = IncidentReportComment::query()->create([
            'report_id' => $incident->id,
            'author_user_id' => $userA->id,
            'comment' => 'Smoke check',
            'is_internal' => true,
        ]);

        $this->assertSame($userA->id, $battle->user?->id);
        $this->assertSame($userB->id, $battle->challenger?->id);
        $this->assertSame($battle->id, $incident->battle?->id);
        $this->assertSame($incident->id, $comment->report?->id);
        $this->assertSame($userA->id, $comment->authorUser?->id);
        $this->assertIsBool($comment->is_internal);
    }

    public function test_ranking_relations_and_casts_work(): void
    {
        $user = User::factory()->create();

        $type = RankingType::query()->create([
            'code' => 'duel_ranking',
            'name' => 'Duel Ranking',
            'source_domain' => 'battle',
            'is_active' => true,
        ]);

        $board = RankingBoard::query()->create([
            'ruleset_id' => $type->id,
            'scope_level' => 'global',
            'is_active' => true,
        ]);

        $score = RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $user->id,
            'points' => 123.45,
            'wins' => 1,
            'losses' => 0,
            'draws' => 0,
            'matches_played' => 1,
            'rank_position' => 1,
        ]);

        $history = RankingHistory::query()->create([
            'leaderboard_id' => $board->id,
            'user_id' => $user->id,
            'source_type' => 'manual_adjustment',
            'source_id' => $user->id,
            'points_delta' => 123.45,
            'occurred_at' => now(),
            'note' => 'baseline',
        ]);

        $this->assertSame($type->id, $board->ruleset?->id);
        $this->assertSame($board->id, $score->leaderboard?->id);
        $this->assertSame($user->id, $score->user?->id);
        $this->assertSame('ranking_history', $history->getTable());
        $this->assertSame($board->id, $history->leaderboard?->id);
        $this->assertIsString($score->points);
        $this->assertIsString($history->points_delta);
    }
}
