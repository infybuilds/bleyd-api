<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use Illuminate\Validation\ValidationException;

class TournamentStandingsService
{
    public function __construct(
        private readonly SwissStandingsService $swissStandings,
        private readonly RoundRobinStandingsService $roundRobinStandings,
        private readonly EliminationStandingsService $eliminationStandings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Tournament $tournament): array
    {
        $tournament->loadMissing(['type', 'format', 'doubleStageSettings.groupStageFormat']);

        if ($this->isDoubleStage($tournament)) {
            return $this->buildDoubleStagePayload($tournament);
        }

        $mode = $this->resolveStandingsMode($tournament);

        return $this->buildForMode($tournament, $mode);
    }

    private function isDoubleStage(Tournament $tournament): bool
    {
        return $this->normalizeMode((string) ($tournament->type?->name ?? '')) === 'double_stage';
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDoubleStagePayload(Tournament $tournament): array
    {
        $groupFormatName = (string) ($tournament->doubleStageSettings?->groupStageFormat?->name ?? '');
        $groupMode = $this->normalizeMode($groupFormatName);

        $finalsFormatName = (string) ($tournament->format?->name ?? '');
        $finalsMode = $this->normalizeMode($finalsFormatName);

        $groupNumbers = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotNull('group_number')
            ->distinct()
            ->orderBy('group_number')
            ->pluck('group_number')
            ->map(static fn ($value): int => (int) $value)
            ->all();

        $groups = [];
        foreach ($groupNumbers as $groupNumber) {
            try {
                $groupPayload = $this->buildForMode($tournament, $groupMode, $groupNumber);
            } catch (ValidationException) {
                continue;
            }

            $groups[] = [
                'group_number' => $groupNumber,
                'mode' => $groupPayload['mode'] ?? $groupMode,
                'columns' => $groupPayload['columns'] ?? [],
                'scoring' => $groupPayload['scoring'] ?? [],
                'ranking_mode' => $groupPayload['ranking_mode'] ?? null,
                'standings' => $groupPayload['standings'] ?? [],
            ];
        }

        $finals = [];
        try {
            $finalsPayload = $this->buildDoubleStageFinalsPayload($tournament, $finalsMode);
            $finals = [
                'mode' => $finalsPayload['mode'] ?? $finalsMode,
                'columns' => $finalsPayload['columns'] ?? [],
                'scoring' => $finalsPayload['scoring'] ?? [],
                'ranking_mode' => $finalsPayload['ranking_mode'] ?? null,
                'standings' => $finalsPayload['standings'] ?? [],
            ];
        } catch (ValidationException) {
            $finals = [
                'mode' => $finalsMode,
                'columns' => [],
                'standings' => [],
            ];
        }

        return [
            'mode' => 'double_stage',
            'group_stage' => [
                'mode' => $groupMode,
                'groups' => $groups,
            ],
            'finals' => $finals,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDoubleStageFinalsPayload(Tournament $tournament, string $finalsMode): array
    {
        $normalizedMode = $this->normalizeMode($finalsMode);
        $isEliminationMode = in_array(
            $normalizedMode,
            ['single', 'single_elimination', 'double', 'double_elimination'],
            true
        );

        if (! $isEliminationMode) {
            return $this->buildForMode($tournament, $normalizedMode);
        }

        $mode = in_array($normalizedMode, ['single', 'single_elimination'], true)
            ? 'single_elimination'
            : 'double_elimination';

        [$participantIds, $roundIds] = $this->resolveDoubleStageFinalsContext($tournament, $mode);

        return [
            'mode' => $mode,
            'columns' => ['rank', 'participant', 'match_w_l_t'],
            'standings' => $participantIds === [] || $roundIds === []
                ? []
                : $this->mapEliminationStandings(
                    $this->eliminationStandings->buildStandings(
                        $tournament,
                        participantIds: $participantIds,
                        roundIds: $roundIds,
                    )
                ),
        ];
    }

    /**
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    private function resolveDoubleStageFinalsContext(Tournament $tournament, string $finalsMode): array
    {
        $roundIds = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->whereRaw(
                "LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?",
                [$finalsMode]
            )
            ->orderBy('round_number')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($roundIds === []) {
            return [[], []];
        }

        $participantIds = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereIn('round_id', $roundIds)
            ->get(['participant1_id', 'participant2_id'])
            ->flatMap(static function (TournamentMatch $match): array {
                return array_values(array_filter([
                    $match->participant1_id !== null ? (int) $match->participant1_id : null,
                    $match->participant2_id !== null ? (int) $match->participant2_id : null,
                ]));
            })
            ->unique()
            ->values()
            ->all();

        return [$participantIds, $roundIds];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildForMode(Tournament $tournament, string $mode, ?int $groupNumber = null): array
    {
        $normalizedMode = $this->normalizeMode($mode);

        if (in_array($normalizedMode, ['single', 'single_elimination', 'double', 'double_elimination'], true)) {
            return [
                'mode' => in_array($normalizedMode, ['single', 'single_elimination'], true)
                    ? 'single_elimination'
                    : 'double_elimination',
                'columns' => ['rank', 'participant', 'match_w_l_t'],
                'standings' => $this->mapEliminationStandings(
                    $this->eliminationStandings->buildStandings($tournament)
                ),
            ];
        }

        if (! in_array($normalizedMode, ['swiss', 'round_robin'], true)) {
            throw ValidationException::withMessages([
                'format' => ['Standings endpoint does not support this tournament mode.'],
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
    private function mapEliminationStandings(array $standings): array
    {
        $mapped = [];

        foreach ($standings as $row) {
            $wins = (int) ($row['wins'] ?? 0);
            $losses = (int) ($row['losses'] ?? 0);
            $draws = (int) ($row['draws'] ?? 0);

            $mapped[] = [
                'rank' => isset($row['rank']) ? (int) $row['rank'] : null,
                'participant_id' => (int) $row['participant_id'],
                'participant' => $this->serializeParticipant(isset($row['participant']) ? $row['participant'] : null),
                'participant_name' => isset($row['participant_name']) ? (string) $row['participant_name'] : null,
                'wins' => $wins,
                'losses' => $losses,
                'draws' => $draws,
                'match_w_l_t' => sprintf('%d - %d - %d', $wins, $losses, $draws),
                'match_history' => isset($row['match_history']) ? (string) $row['match_history'] : '-',
                'status' => (string) ($row['status'] ?? 'active'),
                'score' => (float) ($row['score'] ?? 0),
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
            'blader_name' => $participant->displayName(),
            'display_name' => $participant->displayName(),
            'participant_type' => $participant->participant_type ?? TournamentPlayer::PARTICIPANT_REGISTERED,
            'is_guest' => $participant->isGuest(),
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
