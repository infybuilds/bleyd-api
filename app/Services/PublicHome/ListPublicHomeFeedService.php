<?php

namespace App\Services\PublicHome;

use App\Models\RankingBoard;
use App\Models\RankingScore;
use App\Models\Tournament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class ListPublicHomeFeedService
{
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
        return Cache::remember('public_home_feed:v1', now()->addSeconds(60), function (): array {
            return [
                'tournaments' => $this->listUpcomingTournaments(),
                'top_bladers' => $this->listTopBladers(),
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
