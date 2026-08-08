<?php

namespace Tests\Feature\Api\V1;

use App\Models\Announcement;
use App\Models\NewsArticle;
use App\Models\PlayerProfile;
use App\Models\RankingBoard;
use App\Models\RankingScore;
use App\Models\RankingType;
use App\Models\Sponsor;
use App\Models\Tournament;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicHomeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_home_returns_upcoming_tournaments_and_top_bladers(): void
    {
        $organizer = User::factory()->create();
        $author = User::factory()->create();

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Soonest Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(2),
        ]);

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Later Cup',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(5),
        ]);

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Completed Cup',
            'status' => 'completed',
            'starts_at' => now()->subDays(5),
        ]);

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Private Test Cup',
            'status' => 'registration_open',
            'visibility' => 'private',
            'starts_at' => now()->addDay(),
        ]);

        $type = RankingType::query()->create([
            'code' => 'battle',
            'name' => 'Battle',
            'source_domain' => 'battle',
            'is_active' => true,
        ]);

        $board = RankingBoard::query()->create([
            'ruleset_id' => $type->id,
            'scope_level' => 'global',
            'is_active' => true,
        ]);

        $firstProfile = $this->createUserWithProfile('Alpha Blader');
        $secondProfile = $this->createUserWithProfile('Beta Blader');

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'player_profile_id' => $firstProfile->id,
            'user_id' => $firstProfile->owner_user_id,
            'points' => 200,
            'rank_position' => 1,
        ]);

        RankingScore::query()->create([
            'leaderboard_id' => $board->id,
            'player_profile_id' => $secondProfile->id,
            'user_id' => $secondProfile->owner_user_id,
            'points' => 120,
            'rank_position' => 2,
        ]);

        NewsArticle::factory()->create([
            'author_user_id' => $author->id,
            'title' => 'Live News',
            'summary' => 'Published story',
            'description' => '<script>alert(1)</script><h2>Paragraph one</h2><p>Paragraph two</p>',
            'created_at' => now()->subDay(),
        ]);
        NewsArticle::factory()->inactive()->create([
            'author_user_id' => $author->id,
            'title' => 'Inactive News',
        ]);
        NewsArticle::factory()->expired()->create([
            'author_user_id' => $author->id,
            'title' => 'Expired News',
        ]);

        Announcement::factory()->create([
            'author_user_id' => $author->id,
            'title' => 'Live Announcement',
            'content' => "Published notice\n\nSecond paragraph",
            'created_at' => now()->subHours(4),
        ]);
        Announcement::factory()->inactive()->create([
            'author_user_id' => $author->id,
            'title' => 'Inactive Announcement',
        ]);
        Announcement::factory()->expired()->create([
            'author_user_id' => $author->id,
            'title' => 'Expired Announcement',
        ]);

        Sponsor::factory()->create([
            'name' => 'Active Sponsor',
            'description' => 'Sponsor description',
        ]);
        Sponsor::factory()->inactive()->create([
            'name' => 'Inactive Sponsor',
        ]);

        $response = $this->getJson('/api/v1/public-home')
            ->assertOk()
            ->assertJsonCount(2, 'tournaments')
            ->assertJsonCount(2, 'top_bladers')
            ->assertJsonCount(1, 'news')
            ->assertJsonCount(1, 'announcements')
            ->assertJsonCount(1, 'sponsors')
            ->assertJsonPath('tournaments.0.title', 'Soonest Cup')
            ->assertJsonPath('tournaments.1.title', 'Later Cup')
            ->assertJsonPath('top_bladers.0.name', 'Alpha Blader')
            ->assertJsonPath('top_bladers.0.rank', 1)
            ->assertJsonPath('top_bladers.0.points_label', '200 PTS')
            ->assertJsonPath('top_bladers.1.name', 'Beta Blader')
            ->assertJsonPath('top_bladers.1.rank', 2)
            ->assertJsonPath('news.0.title', 'Live News')
            ->assertJsonPath('news.0.summary', 'Published story')
            ->assertJsonPath('announcements.0.title', 'Live Announcement')
            ->assertJsonPath('announcements.0.content', '<p>Published notice</p><p>Second paragraph</p>')
            ->assertJsonPath('sponsors.0.name', 'Active Sponsor');

        $this->assertSame('<h2>Paragraph one</h2><p>Paragraph two</p>', $response->json('news.0.description'));
        $this->assertStringNotContainsString('<script', (string) $response->json('news.0.description'));
    }

    public function test_public_home_returns_empty_top_bladers_when_no_active_board_exists(): void
    {
        $organizer = User::factory()->create();

        Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Only Tournament',
            'status' => 'registration_open',
            'starts_at' => now()->addDays(1),
        ]);

        $this->getJson('/api/v1/public-home')
            ->assertOk()
            ->assertJsonCount(1, 'tournaments')
            ->assertJsonPath('tournaments.0.title', 'Only Tournament')
            ->assertJsonPath('top_bladers', [])
            ->assertJsonPath('news', [])
            ->assertJsonPath('announcements', [])
            ->assertJsonPath('sponsors', []);
    }

    private function createUserWithProfile(string $bladerName): PlayerProfile
    {
        $user = User::factory()->create([
            'blader_name' => $bladerName,
        ]);

        return app(PlayerProfileSyncService::class)->ensureAccountProfileFor($user);
    }
}
