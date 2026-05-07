<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class EliminationBracketService
{
    /**
     * Build a full elimination bracket (single or double) for the given tournament
     * using the provided seeded player IDs. When generating a finals bracket on top
     * of an existing group stage, pass the current max round number as
     * $roundNumberOffset so new rounds append cleanly.
     *
     * @param  array<int, int>  $seededPlayerIds  ordered list of player IDs; ordering drives seed slots
     * @return array{
     *     rounds: EloquentCollection<int, TournamentRound>,
     *     matches: EloquentCollection<int, TournamentMatch>,
     *     meta: array<string, mixed>
     * }
     */
    public function generate(
        Tournament $tournament,
        array $seededPlayerIds,
        string $bracketType,
        int $roundNumberOffset = 0
    ): array {
        $participantIds = array_values(array_map(static fn (mixed $id): int => (int) $id, $seededPlayerIds));
        $bracketSize = $this->nextPowerOfTwo(count($participantIds));
        $upperRoundsCount = (int) log($bracketSize, 2);

        $isDouble = $bracketType === 'double_elimination';
        $lowerRoundsCount = $isDouble && $upperRoundsCount > 1
            ? ($upperRoundsCount - 1) * 2
            : 0;

        $roundNumber = max(0, $roundNumberOffset);

        [$upperRounds, $lowerRounds, $grandFinalsRound] = $this->createRounds(
            tournament: $tournament,
            bracketType: $bracketType,
            upperRoundsCount: $upperRoundsCount,
            lowerRoundsCount: $lowerRoundsCount,
            isDouble: $isDouble,
            roundNumberStart: $roundNumber
        );

        [$upperMatches, $lowerMatches, $grandFinalsMatch] = $this->createMatches(
            tournament: $tournament,
            bracketSize: $bracketSize,
            upperRounds: $upperRounds,
            lowerRounds: $lowerRounds,
            grandFinalsRound: $grandFinalsRound
        );

        $this->wireUpperNextMatches($upperMatches, $grandFinalsMatch);
        if ($isDouble) {
            $this->wireLowerNextMatches($lowerMatches, $grandFinalsMatch);
        }
        $this->assignSeededFirstRound($upperMatches, $participantIds, $bracketSize);

        if ($isDouble) {
            $this->wireLoserDrops($upperMatches, $lowerMatches, $grandFinalsMatch, $lowerRoundsCount);
        }

        $this->propagateAutomaticByes((int) $tournament->id);

        $allRoundIds = $this->collectRoundIds($upperRounds, $lowerRounds, $grandFinalsRound);
        $allMatchIds = $this->collectMatchIds($upperMatches, $lowerMatches, $grandFinalsMatch);

        $rounds = TournamentRound::query()
            ->whereIn('id', $allRoundIds)
            ->orderBy('round_number')
            ->orderBy('id')
            ->withCount('matches')
            ->get();

        $matches = TournamentMatch::query()
            ->whereIn('id', $allMatchIds)
            ->orderBy('round_id')
            ->orderBy('match_number')
            ->orderBy('id')
            ->with(['round', 'participant1', 'participant2', 'winnerPlayer', 'nextMatch', 'loserNextMatch'])
            ->get();

        return [
            'rounds' => $rounds,
            'matches' => $matches,
            'meta' => [
                'mode' => $bracketType,
                'bracket_size' => $bracketSize,
                'upper_rounds' => $upperRoundsCount,
                'lower_rounds' => $lowerRoundsCount,
                'rounds_created' => $rounds->count(),
                'matches_created' => $matches->count(),
            ],
        ];
    }

    /**
     * @return array{0: array<int, TournamentRound>, 1: array<int, TournamentRound>, 2: ?TournamentRound}
     */
    private function createRounds(
        Tournament $tournament,
        string $bracketType,
        int $upperRoundsCount,
        int $lowerRoundsCount,
        bool $isDouble,
        int $roundNumberStart
    ): array {
        $roundNumber = $roundNumberStart;
        $upperRounds = [];

        for ($i = 1; $i <= $upperRoundsCount; $i++) {
            $upperRounds[$i] = TournamentRound::query()->create([
                'tournament_id' => $tournament->id,
                'round_number' => ++$roundNumber,
                'bracket' => 'upper',
                'bracket_type' => $bracketType,
                'group_name' => $isDouble ? 'Winners Bracket' : null,
            ]);
        }

        $lowerRounds = [];
        for ($i = 1; $i <= $lowerRoundsCount; $i++) {
            $lowerRounds[$i] = TournamentRound::query()->create([
                'tournament_id' => $tournament->id,
                'round_number' => ++$roundNumber,
                'bracket' => 'lower',
                'bracket_type' => $bracketType,
                'group_name' => 'Losers Bracket',
            ]);
        }

        $grandFinalsRound = null;
        if ($isDouble && $upperRoundsCount >= 1 && $lowerRoundsCount > 0) {
            $grandFinalsRound = TournamentRound::query()->create([
                'tournament_id' => $tournament->id,
                'round_number' => ++$roundNumber,
                'bracket' => 'upper',
                'bracket_type' => $bracketType,
                'group_name' => 'Grand Finals',
            ]);
        }

        return [$upperRounds, $lowerRounds, $grandFinalsRound];
    }

    /**
     * @param  array<int, TournamentRound>  $upperRounds
     * @param  array<int, TournamentRound>  $lowerRounds
     * @return array{0: array<int, array<int, TournamentMatch>>, 1: array<int, array<int, TournamentMatch>>, 2: ?TournamentMatch}
     */
    private function createMatches(
        Tournament $tournament,
        int $bracketSize,
        array $upperRounds,
        array $lowerRounds,
        ?TournamentRound $grandFinalsRound
    ): array {
        $upperMatches = [];
        $upperCount = count($upperRounds);

        for ($roundIndex = 1; $roundIndex <= $upperCount; $roundIndex++) {
            $matchCount = (int) ($bracketSize / (2 ** $roundIndex));
            for ($matchNumber = 1; $matchNumber <= $matchCount; $matchNumber++) {
                $upperMatches[$roundIndex][$matchNumber] = TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_id' => $upperRounds[$roundIndex]->id,
                    'match_number' => $matchNumber,
                    'status' => 'pending',
                ]);
            }
        }

        $lowerMatches = [];
        $lowerCount = count($lowerRounds);
        for ($roundIndex = 1; $roundIndex <= $lowerCount; $roundIndex++) {
            $matchCount = $this->lowerRoundMatchCount($bracketSize, $roundIndex);
            for ($matchNumber = 1; $matchNumber <= $matchCount; $matchNumber++) {
                $lowerMatches[$roundIndex][$matchNumber] = TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_id' => $lowerRounds[$roundIndex]->id,
                    'match_number' => $matchNumber,
                    'status' => 'pending',
                ]);
            }
        }

        $grandFinalsMatch = null;
        if ($grandFinalsRound) {
            $grandFinalsMatch = TournamentMatch::query()->create([
                'tournament_id' => $tournament->id,
                'round_id' => $grandFinalsRound->id,
                'match_number' => 1,
                'status' => 'pending',
            ]);
        }

        return [$upperMatches, $lowerMatches, $grandFinalsMatch];
    }

    /**
     * @param  array<int, array<int, TournamentMatch>>  $upperMatches
     */
    private function wireUpperNextMatches(array $upperMatches, ?TournamentMatch $grandFinalsMatch): void
    {
        $roundCount = count($upperMatches);

        for ($roundIndex = 1; $roundIndex < $roundCount; $roundIndex++) {
            $current = $upperMatches[$roundIndex] ?? [];
            $next = $upperMatches[$roundIndex + 1] ?? [];

            foreach ($current as $matchNumber => $match) {
                $targetIndex = intdiv($matchNumber - 1, 2) + 1;
                $nextMatch = $next[$targetIndex] ?? null;
                if (! $nextMatch) {
                    continue;
                }
                $match->next_match_id = (int) $nextMatch->id;
                $match->save();
            }
        }

        if ($grandFinalsMatch && $roundCount > 0) {
            $upperFinal = $upperMatches[$roundCount][1] ?? null;
            if ($upperFinal) {
                $upperFinal->next_match_id = (int) $grandFinalsMatch->id;
                $upperFinal->save();
            }
        }
    }

    /**
     * @param  array<int, array<int, TournamentMatch>>  $lowerMatches
     */
    private function wireLowerNextMatches(array $lowerMatches, ?TournamentMatch $grandFinalsMatch): void
    {
        $roundCount = count($lowerMatches);

        for ($roundIndex = 1; $roundIndex < $roundCount; $roundIndex++) {
            $current = $lowerMatches[$roundIndex] ?? [];
            $next = $lowerMatches[$roundIndex + 1] ?? [];

            foreach ($current as $matchNumber => $match) {
                if ($roundIndex % 2 === 1) {
                    $nextMatch = $next[$matchNumber] ?? null;
                } else {
                    $targetIndex = intdiv($matchNumber - 1, 2) + 1;
                    $nextMatch = $next[$targetIndex] ?? null;
                }

                if (! $nextMatch) {
                    continue;
                }

                $match->next_match_id = (int) $nextMatch->id;
                $match->save();
            }
        }

        if ($grandFinalsMatch && $roundCount > 0) {
            $lowerFinal = $lowerMatches[$roundCount][1] ?? null;
            if ($lowerFinal) {
                $lowerFinal->next_match_id = (int) $grandFinalsMatch->id;
                $lowerFinal->save();
            }
        }
    }

    /**
     * @param  array<int, array<int, TournamentMatch>>  $upperMatches
     * @param  array<int, array<int, TournamentMatch>>  $lowerMatches
     */
    private function wireLoserDrops(
        array $upperMatches,
        array $lowerMatches,
        ?TournamentMatch $grandFinalsMatch,
        int $lowerRoundsCount
    ): void {
        $upperRoundCount = count($upperMatches);

        for ($roundIndex = 1; $roundIndex <= $upperRoundCount; $roundIndex++) {
            $current = $upperMatches[$roundIndex] ?? [];

            foreach ($current as $matchNumber => $match) {
                if ($lowerRoundsCount === 0) {
                    if ($grandFinalsMatch) {
                        $match->loser_next_match_id = (int) $grandFinalsMatch->id;
                        $match->save();
                    }

                    continue;
                }

                if ($roundIndex === 1) {
                    $targetMatchNumber = intdiv($matchNumber - 1, 2) + 1;
                    $target = $lowerMatches[1][$targetMatchNumber] ?? null;

                    if ($target && $this->isByeSourceMatch($match)) {
                        continue;
                    }

                    if ($target && $this->upperFirstRoundPairHasBye($current, $matchNumber)) {
                        $nextLowerMatchId = $target->next_match_id ? (int) $target->next_match_id : null;

                        if ($nextLowerMatchId) {
                            $match->loser_next_match_id = $nextLowerMatchId;
                            $match->save();
                        }

                        continue;
                    }
                } else {
                    $loserRoundIndex = ($roundIndex - 1) * 2;
                    $targetRoundMatches = $lowerMatches[$loserRoundIndex] ?? [];
                    $targetMatchNumber = $this->crossDropMatchNumber($matchNumber, count($targetRoundMatches));
                    $target = $targetRoundMatches[$targetMatchNumber] ?? null;
                }

                if ($target) {
                    $match->loser_next_match_id = (int) $target->id;
                    $match->save();
                }
            }
        }
    }

    /**
     * @param  array<int, TournamentMatch>  $roundMatches
     */
    private function upperFirstRoundPairHasBye(array $roundMatches, int $matchNumber): bool
    {
        $firstMatchNumberInPair = $matchNumber % 2 === 0 ? $matchNumber - 1 : $matchNumber;
        $secondMatchNumberInPair = $firstMatchNumberInPair + 1;

        foreach ([$firstMatchNumberInPair, $secondMatchNumberInPair] as $pairMatchNumber) {
            $pairMatch = $roundMatches[$pairMatchNumber] ?? null;

            if ($pairMatch && $this->isByeSourceMatch($pairMatch)) {
                return true;
            }
        }

        return false;
    }

    private function isByeSourceMatch(TournamentMatch $match): bool
    {
        $hasParticipant1 = $match->participant1_id !== null;
        $hasParticipant2 = $match->participant2_id !== null;

        return $hasParticipant1 xor $hasParticipant2;
    }

    private function crossDropMatchNumber(int $matchNumber, int $targetMatchCount): int
    {
        if ($targetMatchCount <= 1) {
            return 1;
        }

        // Cross upper-round losers into the adjacent lower branch to avoid immediate same-half rematches.
        if ($matchNumber % 2 === 1) {
            return min($matchNumber + 1, $targetMatchCount);
        }

        return $matchNumber - 1;
    }

    /**
     * @param  array<int, array<int, TournamentMatch>>  $upperMatches
     * @param  array<int, int>  $participantIds
     */
    private function assignSeededFirstRound(array $upperMatches, array $participantIds, int $bracketSize): void
    {
        $firstRoundMatches = $upperMatches[1] ?? [];
        if ($firstRoundMatches === []) {
            return;
        }

        $seedOrder = $this->buildBracketSeedOrder($bracketSize);
        $seededSlots = [];
        foreach ($seedOrder as $seed) {
            $seededSlots[] = $participantIds[$seed - 1] ?? null;
        }

        $slotIndex = 0;
        foreach ($firstRoundMatches as $match) {
            $participant1Id = $seededSlots[$slotIndex] ?? null;
            $participant2Id = $seededSlots[$slotIndex + 1] ?? null;
            $slotIndex += 2;

            if ($participant1Id === null && $participant2Id !== null) {
                $participant1Id = $participant2Id;
                $participant2Id = null;
            }

            $match->participant1_id = $participant1Id;
            $match->participant2_id = $participant2Id;
            $match->save();
        }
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

                if ($participant1Id === null && $participant2Id !== null) {
                    $participant1Id = $participant2Id;
                    $participant2Id = null;
                }

                if ($participant1Id === null) {
                    continue;
                }

                // Only auto-complete as a BYE when no upstream feeder match could
                // still populate the empty slot. Otherwise we'd race ahead of an
                // in-progress real match and falsely mark its target as a BYE.
                $hasPendingFeeder = TournamentMatch::query()
                    ->where('tournament_id', $tournamentId)
                    ->where('next_match_id', $match->id)
                    ->where('status', '!=', 'completed')
                    ->exists();

                if ($hasPendingFeeder) {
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

    private function lowerRoundMatchCount(int $bracketSize, int $roundIndex): int
    {
        $tier = intdiv($roundIndex + 1, 2) + 1;

        return max(1, (int) ($bracketSize / (2 ** $tier)));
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
     * @return array<int, int>
     */
    private function buildBracketSeedOrder(int $bracketSize): array
    {
        if ($bracketSize <= 1) {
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

    /**
     * @param  array<int, TournamentRound>  $upperRounds
     * @param  array<int, TournamentRound>  $lowerRounds
     * @return array<int, int>
     */
    private function collectRoundIds(array $upperRounds, array $lowerRounds, ?TournamentRound $grandFinalsRound): array
    {
        $ids = [];
        foreach ($upperRounds as $round) {
            $ids[] = (int) $round->id;
        }
        foreach ($lowerRounds as $round) {
            $ids[] = (int) $round->id;
        }
        if ($grandFinalsRound) {
            $ids[] = (int) $grandFinalsRound->id;
        }

        return $ids;
    }

    /**
     * @param  array<int, array<int, TournamentMatch>>  $upperMatches
     * @param  array<int, array<int, TournamentMatch>>  $lowerMatches
     * @return array<int, int>
     */
    private function collectMatchIds(array $upperMatches, array $lowerMatches, ?TournamentMatch $grandFinalsMatch): array
    {
        $ids = [];
        foreach ($upperMatches as $roundMatches) {
            foreach ($roundMatches as $match) {
                $ids[] = (int) $match->id;
            }
        }
        foreach ($lowerMatches as $roundMatches) {
            foreach ($roundMatches as $match) {
                $ids[] = (int) $match->id;
            }
        }
        if ($grandFinalsMatch) {
            $ids[] = (int) $grandFinalsMatch->id;
        }

        return $ids;
    }
}
