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
    public function __construct(private readonly GenerateSwissRoundService $generateSwissRoundService)
    {
    }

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
                ->with(['format', 'roundRobinSettings'])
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

            $formatKey = $this->resolveTournamentFormatKey($lockedTournament);
            if ($formatKey === null) {
                throw ValidationException::withMessages([
                    'format' => ['Tournament format is required before starting.'],
                ]);
            }

            $activePlayers = TournamentPlayer::query()
                ->where('tournament_id', $lockedTournament->id)
                ->where('status', 'active')
                ->orderByRaw('seed is null')
                ->orderBy('seed')
                ->orderBy('id')
                ->get(['id', 'seed']);

            if ($activePlayers->count() < 2) {
                throw ValidationException::withMessages([
                    'players' => ['At least two active players are required before starting.'],
                ]);
            }

            $lockedTournament->status = 'ongoing';
            $lockedTournament->save();

            $generated = match ($formatKey) {
                'swiss' => $this->generateSwiss($lockedTournament),
                'round_robin' => $this->generateRoundRobin($lockedTournament, $activePlayers),
                'single', 'single_elimination' => $this->generateElimination(
                    tournament: $lockedTournament,
                    activePlayers: $activePlayers,
                    bracketType: 'single_elimination'
                ),
                'double', 'double_elimination' => $this->generateElimination(
                    tournament: $lockedTournament,
                    activePlayers: $activePlayers,
                    bracketType: 'double_elimination'
                ),
                default => throw ValidationException::withMessages([
                    'format' => ["Unsupported tournament format [{$formatKey}] for start generation."],
                ]),
            };

            $lockedTournament->load(['organizerUser', 'category', 'type', 'format', 'registration', 'swissSettings', 'city']);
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
    private function generateRoundRobin(Tournament $tournament, Collection $activePlayers): array
    {
        $rounds = new EloquentCollection();
        $matches = new EloquentCollection();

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
     * @param  Collection<int, TournamentPlayer>  $activePlayers
     * @return array{
     *     rounds: Collection<int, TournamentRound>,
     *     matches: Collection<int, TournamentMatch>,
     *     meta: array<string, mixed>
     * }
     */
    private function generateElimination(
        Tournament $tournament,
        Collection $activePlayers,
        string $bracketType
    ): array {
        $rounds = new EloquentCollection();
        $matches = new EloquentCollection();

        $participantIds = $activePlayers->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $bracketSize = $this->nextPowerOfTwo(count($participantIds));
        $roundCount = (int) log($bracketSize, 2);

        $nextRoundNumber = (int) TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->max('round_number');

        for ($index = 0; $index < $roundCount; $index++) {
            $rounds->push(TournamentRound::query()->create([
                'tournament_id' => $tournament->id,
                'round_number' => ++$nextRoundNumber,
                'bracket' => 'upper',
                'bracket_type' => $bracketType,
            ]));
        }

        $matchesByRound = [];

        for ($roundIndex = 0; $roundIndex < $roundCount; $roundIndex++) {
            $matchCount = (int) ($bracketSize / (2 ** ($roundIndex + 1)));
            $roundMatches = [];

            for ($matchIndex = 0; $matchIndex < $matchCount; $matchIndex++) {
                $match = TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_id' => (int) $rounds[$roundIndex]->id,
                    'match_number' => $matchIndex + 1,
                    'status' => 'pending',
                ]);

                $roundMatches[] = $match;
                $matches->push($match);
            }

            $matchesByRound[$roundIndex] = $roundMatches;
        }

        for ($roundIndex = 0; $roundIndex < $roundCount - 1; $roundIndex++) {
            $currentRoundMatches = $matchesByRound[$roundIndex];
            $nextRoundMatches = $matchesByRound[$roundIndex + 1];

            foreach ($currentRoundMatches as $matchIndex => $match) {
                $nextMatch = $nextRoundMatches[intdiv($matchIndex, 2)] ?? null;
                if (! $nextMatch) {
                    continue;
                }

                $match->next_match_id = (int) $nextMatch->id;
                $match->save();
            }
        }

        $seededSlots = $this->buildSeededSlots($participantIds, $bracketSize);
        foreach ($matchesByRound[0] ?? [] as $matchIndex => $match) {
            $participant1Id = $seededSlots[$matchIndex * 2] ?? null;
            $participant2Id = $seededSlots[($matchIndex * 2) + 1] ?? null;

            if ($participant1Id === null && $participant2Id !== null) {
                $participant1Id = $participant2Id;
                $participant2Id = null;
            }

            $isBye = $participant1Id !== null && $participant2Id === null;

            $match->participant1_id = $participant1Id;
            $match->participant2_id = $participant2Id;
            $match->winner_player_id = $isBye ? $participant1Id : null;
            $match->result = $isBye ? 'bye' : null;
            $match->is_bye = $isBye;
            $match->status = $isBye ? 'completed' : 'pending';
            $match->finished_at = $isBye ? now() : null;
            $match->save();
        }

        $this->propagateAutomaticByes((int) $tournament->id);

        $roundIds = $rounds->pluck('id')->all();
        $matchIds = $matches->pluck('id')->all();

        $rounds = TournamentRound::query()
            ->whereIn('id', $roundIds)
            ->orderBy('round_number')
            ->orderBy('id')
            ->withCount('matches')
            ->get();

        $matches = TournamentMatch::query()
            ->whereIn('id', $matchIds)
            ->orderBy('round_id')
            ->orderBy('match_number')
            ->orderBy('id')
            ->with(['round', 'participant1', 'participant2', 'winnerPlayer', 'nextMatch'])
            ->get();

        return [
            'rounds' => $rounds,
            'matches' => $matches,
            'meta' => [
                'mode' => $bracketType,
                'bracket_size' => $bracketSize,
                'rounds_created' => $rounds->count(),
                'matches_created' => $matches->count(),
            ],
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

    private function nextPowerOfTwo(int $value): int
    {
        $power = 1;

        while ($power < $value) {
            $power *= 2;
        }

        return max(2, $power);
    }

    /**
     * @param  array<int, int>  $participantIds
     * @return array<int, int|null>
     */
    private function buildSeededSlots(array $participantIds, int $bracketSize): array
    {
        $seedOrder = $this->buildBracketSeedOrder($bracketSize);
        $slots = [];

        foreach ($seedOrder as $seed) {
            $slots[] = $participantIds[$seed - 1] ?? null;
        }

        return $slots;
    }

    /**
     * @return array<int, int>
     */
    private function buildBracketSeedOrder(int $bracketSize): array
    {
        if ($bracketSize === 1) {
            return [1];
        }

        $previous = $this->buildBracketSeedOrder(intdiv($bracketSize, 2));
        $order = [];

        foreach ($previous as $seed) {
            $order[] = $seed;
            $order[] = ($bracketSize + 1) - $seed;
        }

        return $order;
    }

    private function propagateAutomaticByes(int $tournamentId): void
    {
        do {
            $changed = false;

            $autoCompleteMatches = TournamentMatch::query()
                ->where('tournament_id', $tournamentId)
                ->where('status', 'pending')
                ->where(function ($query): void {
                    $query->where(function ($sub): void {
                        $sub->whereNotNull('participant1_id')
                            ->whereNull('participant2_id');
                    })->orWhere(function ($sub): void {
                        $sub->whereNull('participant1_id')
                            ->whereNotNull('participant2_id');
                    });
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($autoCompleteMatches as $match) {
                $participant1Id = $match->participant1_id ? (int) $match->participant1_id : null;
                $participant2Id = $match->participant2_id ? (int) $match->participant2_id : null;

                if ($participant1Id === null && $participant2Id === null) {
                    continue;
                }

                if ($participant1Id === null && $participant2Id !== null) {
                    $participant1Id = $participant2Id;
                    $participant2Id = null;
                }

                if ($participant1Id === null) {
                    continue;
                }

                $match->participant1_id = $participant1Id;
                $match->participant2_id = $participant2Id;
                $match->winner_player_id = $participant1Id;
                $match->result = 'bye';
                $match->is_bye = true;
                $match->status = 'completed';
                $match->finished_at = now();
                $match->save();

                if ($match->next_match_id) {
                    $this->assignWinnerToNextMatch(
                        tournamentId: $tournamentId,
                        nextMatchId: (int) $match->next_match_id,
                        winnerPlayerId: $participant1Id
                    );
                }

                $changed = true;
            }
        } while ($changed);
    }

    private function assignWinnerToNextMatch(int $tournamentId, int $nextMatchId, int $winnerPlayerId): void
    {
        $nextMatch = TournamentMatch::query()
            ->where('id', $nextMatchId)
            ->where('tournament_id', $tournamentId)
            ->lockForUpdate()
            ->first();

        if (! $nextMatch) {
            return;
        }

        if ((int) ($nextMatch->participant1_id ?? 0) === $winnerPlayerId
            || (int) ($nextMatch->participant2_id ?? 0) === $winnerPlayerId) {
            return;
        }

        if ($nextMatch->participant1_id === null) {
            $nextMatch->participant1_id = $winnerPlayerId;
            $nextMatch->save();

            return;
        }

        if ($nextMatch->participant2_id === null) {
            $nextMatch->participant2_id = $winnerPlayerId;
            $nextMatch->save();
        }
    }

    private function resolveTournamentFormatKey(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('format')) {
            return $this->normalizeFormatKey($tournament->format?->name);
        }

        $name = $tournament->format()->value('name');

        return $this->normalizeFormatKey(is_string($name) ? $name : null);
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
