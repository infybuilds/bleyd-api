<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StartTournamentService
{
    public function __construct(
        private readonly GenerateSwissRoundService $generateSwissRoundService,
        private readonly EliminationBracketService $eliminationBracketService,
        private readonly AutoAssignTournamentStationsService $autoAssignTournamentStationsService,
    ) {}

    /**
     * @return array{
     *     tournament: Tournament,
     *     rounds: Collection<int, TournamentRound>,
     *     matches: Collection<int, TournamentMatch>,
     *     meta: array<string, mixed>
     * }
     */
    public function handle(Tournament $tournament): array
    {
        return DB::transaction(function () use ($tournament): array {
            $lockedTournament = Tournament::query()
                ->whereKey($tournament->id)
                ->with(['type', 'format', 'registration', 'roundRobinSettings', 'doubleStageSettings.groupStageFormat'])
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedTournament->status, ['completed', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Completed or cancelled tournaments cannot be started.'],
                ]);
            }

            if ($lockedTournament->status === 'ongoing') {
                throw ValidationException::withMessages([
                    'status' => ['Tournament is already ongoing.'],
                ]);
            }

            $hasExistingRounds = TournamentRound::query()
                ->where('tournament_id', $lockedTournament->id)
                ->lockForUpdate()
                ->exists();

            if ($hasExistingRounds) {
                throw ValidationException::withMessages([
                    'rounds' => ['Bracket rounds already exist for this tournament.'],
                ]);
            }

            $typeKey = $this->resolveTournamentTypeKey($lockedTournament);
            $formatKey = $this->resolveTournamentFormatKey($lockedTournament);
            if ($formatKey === null) {
                throw ValidationException::withMessages([
                    'format' => ['Tournament format is required before starting.'],
                ]);
            }

            $activePlayers = TournamentPlayer::query()
                ->where('tournament_id', $lockedTournament->id)
                ->where('status', 'active')
                ->when(
                    (bool) ($lockedTournament->registration?->require_check_in ?? false),
                    fn ($query) => $query->whereNotNull('checked_in_at')
                )
                ->orderByRaw('seed is null')
                ->orderBy('seed')
                ->orderBy('id')
                ->get(['id', 'seed']);

            if ($activePlayers->count() < 2) {
                throw ValidationException::withMessages([
                    'players' => [($lockedTournament->registration?->require_check_in ?? false)
                        ? 'At least two checked-in active players are required before starting.'
                        : 'At least two active players are required before starting.'],
                ]);
            }

            $lockedTournament->status = 'ongoing';
            $lockedTournament->save();

            $generated = $typeKey === 'double_stage'
                ? $this->generateDoubleStage($lockedTournament, $activePlayers)
                : match ($formatKey) {
                    'swiss' => $this->generateSwiss($lockedTournament),
                    'round_robin' => $this->generateRoundRobin($lockedTournament, $activePlayers),
                    'single', 'single_elimination' => $this->eliminationBracketService->generate(
                        tournament: $lockedTournament,
                        seededPlayerIds: $activePlayers->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all(),
                        bracketType: 'single_elimination',
                        roundNumberOffset: 0,
                    ),
                    'double', 'double_elimination' => $this->eliminationBracketService->generate(
                        tournament: $lockedTournament,
                        seededPlayerIds: $activePlayers->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all(),
                        bracketType: 'double_elimination',
                        roundNumberOffset: 0,
                    ),
                    default => throw ValidationException::withMessages([
                        'format' => ["Unsupported tournament format [{$formatKey}] for start generation."],
                    ]),
                };

            $this->autoAssignTournamentStationsService->handle($lockedTournament);

            $generatedMatchIds = $generated['matches']
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $generated['matches'] = $generatedMatchIds === []
                ? new EloquentCollection
                : TournamentMatch::query()
                    ->whereIn('id', $generatedMatchIds)
                    ->orderBy('round_id')
                    ->orderBy('match_number')
                    ->orderBy('id')
                    ->with(['round', 'station', 'participant1', 'participant2', 'winnerPlayer'])
                    ->get();

            $lockedTournament->load([
                'organizerUser',
                'category',
                'type',
                'format',
                'registration',
                'swissSettings',
                'doubleStageSettings.groupStageFormat',
                'city',
            ]);
            $lockedTournament->loadCount('players');

            return [
                'tournament' => $lockedTournament,
                'rounds' => $generated['rounds'],
                'matches' => $generated['matches'],
                'meta' => $generated['meta'],
            ];
        });
    }

    /**
     * @return array{
     *     rounds: Collection<int, TournamentRound>,
     *     matches: Collection<int, TournamentMatch>,
     *     meta: array<string, mixed>
     * }
     */
    private function generateSwiss(Tournament $tournament): array
    {
        $generated = $this->generateSwissRoundService->handle($tournament);
        $rounds = new EloquentCollection([$generated['round']]);

        return [
            'rounds' => $rounds,
            'matches' => $generated['matches'],
            'meta' => [
                'mode' => 'swiss',
                ...$generated['meta'],
            ],
        ];
    }

    /**
     * @param  Collection<int, TournamentPlayer>  $activePlayers
     * @return array{
     *     rounds: Collection<int, TournamentRound>,
     *     matches: Collection<int, TournamentMatch>,
     *     meta: array<string, mixed>
     * }
     */
    private function generateDoubleStage(Tournament $tournament, Collection $activePlayers): array
    {
        $groupStageFormatKey = $this->resolveDoubleStageGroupStageFormatKey($tournament);
        if (! in_array($groupStageFormatKey, ['swiss', 'round_robin'], true)) {
            throw ValidationException::withMessages([
                'double_stage_group_format' => ['Double-stage group stage format must be swiss or round_robin.'],
            ]);
        }

        $configuredGroupSize = (int) ($tournament->doubleStageSettings?->group_size ?? 4);
        $groupSize = max(2, $configuredGroupSize);
        $activePlayerIds = $activePlayers
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
        $groups = $this->buildDoubleStageGroups($activePlayerIds, $groupSize);

        TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->update([
                'group_number' => null,
                'final_rank' => null,
                'score' => null,
                'wins' => 0,
                'losses' => 0,
                'draws' => 0,
            ]);

        $rounds = new EloquentCollection;
        $matches = new EloquentCollection;
        $roundNumber = 1;

        foreach ($groups as $groupNumber => $playerIds) {
            TournamentPlayer::query()
                ->where('tournament_id', $tournament->id)
                ->whereIn('id', $playerIds)
                ->update(['group_number' => $groupNumber]);

            if ($groupStageFormatKey === 'swiss') {
                $groupGenerated = $this->createDoubleStageSwissGroupRound($tournament, $groupNumber, $roundNumber, $playerIds);

                $rounds->push($groupGenerated['round']);
                $groupGenerated['matches']->each(static function (TournamentMatch $match) use ($matches): void {
                    $matches->push($match);
                });

                continue;
            }

            $groupGenerated = $this->createDoubleStageRoundRobinGroupRounds($tournament, $groupNumber, $roundNumber, $playerIds);

            $groupGenerated['rounds']->each(static function (TournamentRound $round) use ($rounds): void {
                $rounds->push($round);
            });
            $groupGenerated['matches']->each(static function (TournamentMatch $match) use ($matches): void {
                $matches->push($match);
            });
        }

        $roundIds = $rounds->pluck('id')->all();
        $matchIds = $matches->pluck('id')->all();

        $rounds = TournamentRound::query()
            ->whereIn('id', $roundIds)
            ->orderBy('round_number')
            ->orderBy('group_number')
            ->orderBy('id')
            ->withCount('matches')
            ->get();

        $matches = TournamentMatch::query()
            ->whereIn('id', $matchIds)
            ->orderBy('round_id')
            ->orderBy('match_number')
            ->orderBy('id')
            ->with(['round', 'participant1', 'participant2', 'winnerPlayer'])
            ->get();

        return [
            'rounds' => $rounds,
            'matches' => $matches,
            'meta' => [
                'mode' => 'double_stage',
                'group_stage_format' => $groupStageFormatKey,
                'group_size' => $groupSize,
                'groups_created' => count($groups),
                'rounds_created' => $rounds->count(),
                'matches_created' => $matches->count(),
            ],
        ];
    }

    /**
     * @param  Collection<int, TournamentPlayer>  $activePlayers
     * @return array{
     *     rounds: Collection<int, TournamentRound>,
     *     matches: Collection<int, TournamentMatch>,
     *     meta: array<string, mixed>
     * }
     */
    private function generateRoundRobin(Tournament $tournament, Collection $activePlayers): array
    {
        $rounds = new EloquentCollection;
        $matches = new EloquentCollection;

        $playerIds = $activePlayers->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        if (count($playerIds) % 2 === 1) {
            $playerIds[] = null;
        }

        $roundsPerOpponent = (int) ($tournament->roundRobinSettings?->rounds_per_opponent ?? 1);
        $roundsPerOpponent = max(1, min($roundsPerOpponent, 4));

        $rotation = $playerIds;
        $baseRounds = max(1, count($rotation) - 1);
        $nextRoundNumber = (int) TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->max('round_number');

        for ($cycle = 1; $cycle <= $roundsPerOpponent; $cycle++) {
            for ($roundIndex = 1; $roundIndex <= $baseRounds; $roundIndex++) {
                $round = TournamentRound::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_number' => ++$nextRoundNumber,
                    'group_name' => $roundsPerOpponent > 1 ? "Cycle {$cycle}" : 'Group Stage',
                    'bracket' => 'upper',
                    'bracket_type' => 'round_robin',
                ]);

                $rounds->push($round);

                $pairCount = intdiv(count($rotation), 2);
                $matchNumber = 1;

                for ($pairIndex = 0; $pairIndex < $pairCount; $pairIndex++) {
                    $participant1Id = $rotation[$pairIndex];
                    $participant2Id = $rotation[(count($rotation) - 1) - $pairIndex];

                    if ($participant1Id === null && $participant2Id === null) {
                        continue;
                    }

                    if ($participant1Id === null && $participant2Id !== null) {
                        $participant1Id = $participant2Id;
                        $participant2Id = null;
                    }

                    $isBye = $participant2Id === null;

                    $matches->push(TournamentMatch::query()->create([
                        'tournament_id' => $tournament->id,
                        'round_id' => $round->id,
                        'participant1_id' => $participant1Id,
                        'participant2_id' => $participant2Id,
                        'winner_player_id' => $isBye ? $participant1Id : null,
                        'result' => $isBye ? 'bye' : null,
                        'is_bye' => $isBye,
                        'match_number' => $matchNumber++,
                        'status' => $isBye ? 'completed' : 'pending',
                        'finished_at' => $isBye ? now() : null,
                    ]));
                }

                $rotation = $this->rotateRoundRobinSlots($rotation);
            }
        }

        $rounds->loadCount('matches');
        $matches->load(['round', 'participant1', 'participant2', 'winnerPlayer']);

        return [
            'rounds' => $rounds,
            'matches' => $matches,
            'meta' => [
                'mode' => 'round_robin',
                'rounds_per_opponent' => $roundsPerOpponent,
                'rounds_created' => $rounds->count(),
                'matches_created' => $matches->count(),
            ],
        ];
    }

    /**
     * @param  array<int, int>  $playerIds
     * @return array<int, array<int, int>>
     */
    private function buildDoubleStageGroups(array $playerIds, int $groupSize): array
    {
        $playerCount = count($playerIds);
        if ($playerCount === 0) {
            return [];
        }

        $maxGroupCountWithoutSingletons = max(1, intdiv($playerCount, 2));
        $preferredGroupCount = (int) ceil($playerCount / $groupSize);
        $groupCount = max(1, min($preferredGroupCount, $maxGroupCountWithoutSingletons));
        $groups = [];

        for ($groupNumber = 1; $groupNumber <= $groupCount; $groupNumber++) {
            $groups[$groupNumber] = [];
        }

        $groupIndex = 0;
        $direction = 1;

        foreach ($playerIds as $playerId) {
            $groupNumber = $groupIndex + 1;
            $groups[$groupNumber][] = $playerId;

            if ($groupCount === 1) {
                continue;
            }

            if ($direction === 1) {
                if ($groupIndex === $groupCount - 1) {
                    $direction = -1;
                } else {
                    $groupIndex++;
                }

                continue;
            }

            if ($groupIndex === 0) {
                $direction = 1;
            } else {
                $groupIndex--;
            }
        }

        return $groups;
    }

    /**
     * @param  array<int, int>  $playerIds
     * @return array{rounds: EloquentCollection<int, TournamentRound>, matches: EloquentCollection<int, TournamentMatch>}
     */
    private function createDoubleStageRoundRobinGroupRounds(
        Tournament $tournament,
        int $groupNumber,
        int $roundNumber,
        array $playerIds
    ): array {
        $createdRounds = new EloquentCollection;
        $createdMatches = new EloquentCollection;

        if (count($playerIds) < 2) {
            return [
                'rounds' => $createdRounds,
                'matches' => $createdMatches,
            ];
        }

        $roundsPerOpponent = $this->resolveRoundRobinRoundsPerOpponent($tournament);
        $rotation = array_values($playerIds);

        if (count($rotation) % 2 === 1) {
            $rotation[] = null;
        }

        $baseRounds = max(1, count($rotation) - 1);

        for ($cycle = 1; $cycle <= $roundsPerOpponent; $cycle++) {
            for ($roundIndex = 1; $roundIndex <= $baseRounds; $roundIndex++) {
                $groupRoundNumber = $roundNumber + (($cycle - 1) * $baseRounds) + $roundIndex - 1;

                $round = TournamentRound::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_number' => $groupRoundNumber,
                    'group_name' => $roundsPerOpponent > 1
                        ? "Group {$groupNumber} Cycle {$cycle}"
                        : "Group {$groupNumber}",
                    'bracket' => 'upper',
                    'bracket_type' => 'round_robin',
                    'group_number' => $groupNumber,
                ]);

                $createdRounds->push($round);

                $matchNumber = 1;
                $pairCount = intdiv(count($rotation), 2);

                for ($pairIndex = 0; $pairIndex < $pairCount; $pairIndex++) {
                    $participant1Id = $rotation[$pairIndex];
                    $participant2Id = $rotation[(count($rotation) - 1) - $pairIndex];

                    if ($cycle % 2 === 0) {
                        [$participant1Id, $participant2Id] = [$participant2Id, $participant1Id];
                    }

                    if ($participant1Id === null || $participant2Id === null) {
                        continue;
                    }

                    $createdMatches->push(TournamentMatch::query()->create([
                        'tournament_id' => $tournament->id,
                        'round_id' => $round->id,
                        'participant1_id' => $participant1Id,
                        'participant2_id' => $participant2Id,
                        'match_number' => $matchNumber++,
                        'status' => 'pending',
                    ]));
                }

                $rotation = $this->rotateRoundRobinSlots($rotation);
            }
        }

        return [
            'rounds' => $createdRounds,
            'matches' => $createdMatches,
        ];
    }

    private function resolveRoundRobinRoundsPerOpponent(Tournament $tournament): int
    {
        $roundsPerOpponent = (int) ($tournament->roundRobinSettings?->rounds_per_opponent ?? 1);

        return max(1, min($roundsPerOpponent, 4));
    }

    /**
     * @param  array<int, int>  $playerIds
     * @return array{round: TournamentRound, matches: Collection<int, TournamentMatch>}
     */
    private function createDoubleStageSwissGroupRound(
        Tournament $tournament,
        int $groupNumber,
        int $roundNumber,
        array $playerIds
    ): array {
        $round = TournamentRound::query()->create([
            'tournament_id' => $tournament->id,
            'round_number' => $roundNumber,
            'group_name' => "Group {$groupNumber}",
            'bracket' => 'upper',
            'bracket_type' => 'swiss',
            'group_number' => $groupNumber,
        ]);

        $createdMatches = new EloquentCollection;
        $matchNumber = 1;
        $playerCount = count($playerIds);

        for ($index = 0; $index < $playerCount; $index += 2) {
            $participant1Id = $playerIds[$index] ?? null;
            $participant2Id = $playerIds[$index + 1] ?? null;

            if ($participant1Id === null) {
                continue;
            }

            if ($participant2Id === null) {
                $createdMatches->push(TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_id' => $round->id,
                    'participant1_id' => $participant1Id,
                    'participant2_id' => null,
                    'winner_player_id' => $participant1Id,
                    'result' => 'bye',
                    'is_bye' => true,
                    'match_number' => $matchNumber++,
                    'status' => 'completed',
                    'finished_at' => now(),
                ]));

                continue;
            }

            $createdMatches->push(TournamentMatch::query()->create([
                'tournament_id' => $tournament->id,
                'round_id' => $round->id,
                'participant1_id' => $participant1Id,
                'participant2_id' => $participant2Id,
                'match_number' => $matchNumber++,
                'status' => 'pending',
            ]));
        }

        return [
            'round' => $round,
            'matches' => $createdMatches,
        ];
    }

    /**
     * @param  array<int, int|null>  $slots
     * @return array<int, int|null>
     */
    private function rotateRoundRobinSlots(array $slots): array
    {
        if (count($slots) <= 2) {
            return $slots;
        }

        $fixed = $slots[0];
        $rest = array_slice($slots, 1);
        $last = array_pop($rest);

        array_unshift($rest, $last);

        return array_merge([$fixed], $rest);
    }

    private function resolveTournamentFormatKey(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('format')) {
            return $this->normalizeFormatKey($tournament->format?->name);
        }

        $name = $tournament->format()->value('name');

        return $this->normalizeFormatKey(is_string($name) ? $name : null);
    }

    private function resolveTournamentTypeKey(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('type')) {
            return $this->normalizeFormatKey($tournament->type?->name);
        }

        $name = $tournament->type()->value('name');

        return $this->normalizeFormatKey(is_string($name) ? $name : null);
    }

    private function resolveDoubleStageGroupStageFormatKey(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('doubleStageSettings') && $tournament->doubleStageSettings) {
            $groupStageFormat = $tournament->doubleStageSettings->relationLoaded('groupStageFormat')
                ? $tournament->doubleStageSettings->groupStageFormat
                : $tournament->doubleStageSettings->groupStageFormat()->first();

            return $this->normalizeFormatKey($groupStageFormat?->name);
        }

        $settings = $tournament->doubleStageSettings()->with('groupStageFormat')->first();

        return $this->normalizeFormatKey($settings?->groupStageFormat?->name);
    }

    private function normalizeFormatKey(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $normalized = strtolower(trim($value));
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized);

        return is_string($normalized) && $normalized !== ''
            ? $normalized
            : null;
    }
}
