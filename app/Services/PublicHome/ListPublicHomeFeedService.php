<?php

namespace App\Services\PublicHome;

use App\Models\Announcement;
use App\Models\NewsArticle;
use App\Models\RankingBoard;
use App\Models\RankingScore;
use App\Models\Sponsor;
use App\Models\Tournament;
use App\Services\Support\RichTextSanitizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class ListPublicHomeFeedService
{
    public function __construct(
        private readonly RichTextSanitizer $richTextSanitizer,
    ) {}

    /**
     * @var array<int, string>
     */
    private const UPCOMING_EXCLUDED_STATUSES = [
        'ongoing',
        'completed',
        'cancelled',
    ];

    /**
     * @return array<string, mixed>
     */
    public function handle(): array
    {
        return Cache::remember('public_home_feed:v3', now()->addSeconds(60), function (): array {
            return [
                'tournaments' => $this->listUpcomingTournaments(),
                'top_bladers' => $this->listTopBladers(),
                'news' => $this->listNewsArticles(),
                'announcements' => $this->listAnnouncements(),
                'sponsors' => $this->listSponsors(),
            ];
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listUpcomingTournaments(): array
    {
        return Tournament::query()
            ->select(['id', 'slug', 'title', 'starts_at', 'city_id'])
            ->with(['city:id,name'])
            ->where('visibility', 'public')
            ->whereNotIn('status', self::UPCOMING_EXCLUDED_STATUSES)
            ->where(function (Builder $builder): void {
                $builder
                    ->whereNull('starts_at')
                    ->orWhere('starts_at', '>=', now());
            })
            ->orderByRaw('case when starts_at is null then 1 else 0 end')
            ->orderBy('starts_at')
            ->limit(5)
            ->get()
            ->map(fn (Tournament $tournament): array => [
                'id' => (string) ($tournament->slug ?: $tournament->id),
                'title' => $tournament->title ?: 'Untitled Tournament',
                'city' => $tournament->city?->name ?: 'TBA',
                'date_label' => $tournament->starts_at?->format('M j, Y') ?: 'TBA',
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listTopBladers(): array
    {
        $activeBoardId = RankingBoard::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');

        if (! $activeBoardId) {
            return [];
        }

        return RankingScore::query()
            ->select(['id', 'leaderboard_id', 'player_profile_id', 'rank_position', 'points'])
            ->with([
                'playerProfile:id,blader_name,city_id',
                'playerProfile.city:id,name',
            ])
            ->where('leaderboard_id', (int) $activeBoardId)
            ->orderByDesc('points')
            ->orderBy('rank_position')
            ->orderBy('id')
            ->limit(5)
            ->get()
            ->values()
            ->map(fn (RankingScore $score, int $index): array => [
                'id' => (string) $score->id,
                'rank' => $score->rank_position && $score->rank_position > 0
                    ? (int) $score->rank_position
                    : $index + 1,
                'name' => $score->playerProfile?->blader_name ?: 'Unknown Blader',
                'city' => $score->playerProfile?->city?->name ?: 'Unknown City',
                'points_label' => sprintf('%s PTS', $this->normalizePoints($score->points)),
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listNewsArticles(): array
    {
        return NewsArticle::query()
            ->select(['id', 'title', 'summary', 'description', 'picture', 'created_at', 'expires_at', 'status'])
            ->where('status', 'active')
            ->where(function (Builder $builder): void {
                $builder
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get()
            ->map(fn (NewsArticle $article): array => [
                'id' => (string) $article->id,
                'title' => $article->title ?: 'Untitled News',
                'summary' => $article->summary ?: '',
                'description' => $this->richTextSanitizer->sanitize($article->description),
                'picture_url' => $article->picture
                    ? Storage::disk('public')->url($article->picture)
                    : null,
                'date_label' => $article->created_at?->format('M j, Y') ?: 'Recently',
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listAnnouncements(): array
    {
        return Announcement::query()
            ->select(['id', 'title', 'content', 'created_at', 'expires_at', 'status'])
            ->where('status', 'active')
            ->where(function (Builder $builder): void {
                $builder
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get()
            ->map(fn (Announcement $announcement): array => [
                'id' => (string) $announcement->id,
                'title' => $announcement->title ?: 'Announcement',
                'content' => $this->richTextSanitizer->sanitize($announcement->content) ?? '',
                'date_label' => $announcement->created_at?->format('M j, Y') ?: 'Recently',
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listSponsors(): array
    {
        return Sponsor::query()
            ->select(['id', 'name', 'description', 'picture', 'status'])
            ->where('status', 'active')
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->map(fn (Sponsor $sponsor): array => [
                'id' => (string) $sponsor->id,
                'name' => $sponsor->name ?: 'Sponsor',
                'description' => $sponsor->description ?: '',
                'picture_url' => $sponsor->picture
                    ? Storage::disk('public')->url($sponsor->picture)
                    : null,
            ])
            ->values()
            ->all();
    }

    private function normalizePoints(mixed $points): string
    {
        if (is_numeric($points)) {
            $normalized = rtrim(rtrim(number_format((float) $points, 2, '.', ''), '0'), '.');

            return $normalized !== '' ? $normalized : '0';
        }

        if (is_string($points) && trim($points) !== '') {
            $trimmed = trim($points);

            if (is_numeric($trimmed)) {
                $normalized = rtrim(rtrim(number_format((float) $trimmed, 2, '.', ''), '0'), '.');

                return $normalized !== '' ? $normalized : '0';
            }

            return $trimmed;
        }

        return '0';
    }
}
