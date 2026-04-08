<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentPlayer;
use Illuminate\Validation\ValidationException;

class TournamentStandingsService
{
    public function __construct(
        private readonly SwissStandingsService $swissStandings,
        private readonly RoundRobinStandingsService $roundRobinStandings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Tournament $tournament): array
    {
        $mode = $this->resolveStandingsMode($tournament);

        return $this->buildForMode($tournament, $mode);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildForMode(Tournament $tournament, string $mode, ?int $groupNumber = null): array
    {
        $normalizedMode = $this->normalizeMode($mode);

        if (! in_array($normalizedMode, ['swiss', 'round_robin'], true)) {
            throw ValidationException::withMessages([
                'format' => ['Standings endpoint currently supports swiss and round_robin tournaments only.'],
            ]);
        }

        if ($normalizedMode === 'swiss') {
            $payload = $this->swissStandings->buildStandings($tournament, $groupNumber);

            return [
                'mode' => 'swiss',
                'columns' => [
                    'rank',
                    'participant',
                    'match_w_l_t',
                    'score',
                    'pts_scored',
                    'pts_diff',
                    'buchholz',
                    'tb',
                ],
                'scoring' => $payload['scoring'],
                'standings' => $this->mapSwissStandings($payload['standings']),
            ];
        }

        $payload = $this->roundRobinStandings->buildStandings($tournament, $groupNumber);

        return [
            'mode' => 'round_robin',
            'columns' => [
                'rank',
                'participant',
                'played',
                'remaining',
                'match_w_l_t',
                'tb',
                'set_wins',
                'set_ties',
                'pts',
            ],
            'scoring' => $payload['scoring'],
            'ranking_mode' => $payload['ranking_mode'],
            'standings' => $this->mapRoundRobinStandings($payload['standings']),
        ];
    }

    public function syncTournamentPlayerStats(Tournament $tournament, string $mode, ?int $groupNumber = null): void
    {
        $payload = $this->buildForMode($tournament, $mode, $groupNumber);

        $rows = $payload['standings'] ?? [];
        if (! is_array($rows)) {
            return;
        }

        $tournamentPlayerIds = [];

        foreach ($rows as $entry) {
            if (! is_array($entry) || ! isset($entry['participant_id'])) {
                continue;
            }

            $playerId = (int) $entry['participant_id'];
            $tournamentPlayerIds[] = $playerId;

            TournamentPlayer::query()
                ->where('id', $playerId)
                ->where('tournament_id', $tournament->id)
                ->when($groupNumber !== null, function ($query) use ($groupNumber): void {
                    $query->where('group_number', $groupNumber);
                })
                ->update([
                    'wins' => (int) ($entry['wins'] ?? 0),
                    'losses' => (int) ($entry['losses'] ?? 0),
                    'draws' => (int) ($entry['draws'] ?? 0),
                    'score' => (float) ($entry['score'] ?? $entry['pts'] ?? 0),
                    'final_rank' => (int) ($entry['rank'] ?? 0),
                ]);
        }

        $resetQuery = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->when($groupNumber !== null, function ($query) use ($groupNumber): void {
                $query->where('group_number', $groupNumber);
            });

        if ($tournamentPlayerIds !== []) {
            $resetQuery->whereNotIn('id', $tournamentPlayerIds);
        }

        $resetQuery->update(['final_rank' => null]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $standings
     * @return array<int, array<string, mixed>>
     */
    private function mapSwissStandings(array $standings): array
    {
        $mapped = [];

        foreach ($standings as $index => $row) {
            $mapped[] = [
                'rank' => $index + 1,
                'participant_id' => (int) $row['participant_id'],
                'participant' => $this->serializeParticipant(isset($row['participant']) ? $row['participant'] : null),
                'wins' => (int) $row['wins'],
                'losses' => (int) $row['losses'],
                'draws' => (int) $row['draws'],
                'match_w_l_t' => sprintf('%d - %d - %d', (int) $row['wins'], (int) $row['losses'], (int) $row['draws']),
                'pts_scored' => (int) $row['points_scored'],
                'score' => (float) $row['points'],
                'pts_diff' => (int) $row['points_diff'],
                'buchholz' => (float) $row['buchholz'],
                'tb' => (int) $row['tb'],
                'matches_played' => (int) $row['matches_played'],
                'seed' => isset($row['seed']) ? (int) $row['seed'] : null,
            ];
        }

        return $mapped;
    }

    /**
     * @param  array<int, array<string, mixed>>  $standings
     * @return array<int, array<string, mixed>>
     */
    private function mapRoundRobinStandings(array $standings): array
    {
        $mapped = [];

        foreach ($standings as $index => $row) {
            $mapped[] = [
                'rank' => $index + 1,
                'participant_id' => (int) $row['participant_id'],
                'participant' => $this->serializeParticipant(isset($row['participant']) ? $row['participant'] : null),
                'played' => (int) $row['played'],
                'remaining' => (int) $row['remaining'],
                'wins' => (int) $row['wins'],
                'losses' => (int) $row['losses'],
                'draws' => (int) $row['draws'],
                'match_w_l_t' => sprintf('%d - %d - %d', (int) $row['wins'], (int) $row['losses'], (int) $row['draws']),
                'tb' => (int) $row['tb'],
                'set_wins' => (int) $row['set_wins'],
                'set_ties' => (int) $row['set_ties'],
                'pts' => (float) $row['points'],
                'score' => (float) $row['points'],
                'pts_diff' => (int) $row['points_diff'],
                'matches_played' => (int) $row['matches_played'],
                'seed' => isset($row['seed']) ? (int) $row['seed'] : null,
            ];
        }

        return $mapped;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeParticipant(mixed $participant): ?array
    {
        if (! $participant instanceof TournamentPlayer) {
            return null;
        }

        return [
            'id' => $participant->id,
            'user_id' => $participant->player_profile_id,
            'seed' => $participant->seed,
            'blader_name' => $participant->playerProfile?->blader_name,
        ];
    }

    private function resolveStandingsMode(Tournament $tournament): string
    {
        if ($tournament->relationLoaded('format')) {
            $fromFormat = $this->normalizeMode((string) ($tournament->format?->name ?? ''));
            if ($fromFormat !== '') {
                return $fromFormat;
            }
        }

        $formatName = (string) ($tournament->format()->value('name') ?? '');
        $fromFormat = $this->normalizeMode($formatName);
        if ($fromFormat !== '') {
            return $fromFormat;
        }

        $roundBracketType = (string) ($tournament->rounds()
            ->whereNotNull('bracket_type')
            ->orderByDesc('id')
            ->value('bracket_type') ?? '');

        return $this->normalizeMode($roundBracketType);
    }

    private function normalizeMode(string $mode): string
    {
        $normalized = strtolower(trim($mode));
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized);

        if (! is_string($normalized)) {
            return '';
        }

        return $normalized;
    }
}
