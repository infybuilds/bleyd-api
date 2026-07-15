<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRound;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReportTournamentMatchResultService
{
    public function __construct(
        private readonly TournamentStandingsService $standingsService,
        private readonly GenerateSwissRoundService $generateSwissRoundService,
        private readonly GenerateDoubleStageGroupSwissRoundService $generateDoubleStageGroupSwissRoundService,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(Tournament $tournament, TournamentMatch $match, array $payload): TournamentMatch
    {
        $matchId = (int) $match->id;
        $tournamentFormatKey = $this->resolveTournamentFormatKey($tournament);

        return DB::transaction(function () use ($tournament, $tournamentFormatKey, $matchId, $payload): TournamentMatch {
            if ($tournament->status !== 'ongoing') {
                throw ValidationException::withMessages([
                    'tournament_status' => ['Match results can only be reported while the tournament is ongoing.'],
                ]);
            }

            $lockedMatch = TournamentMatch::query()
                ->where('id', $matchId)
                ->where('tournament_id', $tournament->id)
                ->with('round:id,bracket,bracket_type,round_number,group_number')
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedMatch->status === 'completed') {
                throw ValidationException::withMessages([
                    'status' => ['Completed matches cannot be reported again.'],
                ]);
            }

            if (! in_array($lockedMatch->status, ['pending', 'ongoing'], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Only pending or ongoing matches can be completed.'],
                ]);
            }

            $result = (string) ($payload['result'] ?? '');
            $winnerFromPayload = isset($payload['winner_player_id']) ? (int) $payload['winner_player_id'] : null;

            $this->assertDrawAllowedForContext(
                result: $result,
                tournamentFormatKey: $tournamentFormatKey,
                roundBracketType: $this->normalizeFormatKey($lockedMatch->round?->bracket_type)
            );

            $participant1Id = $lockedMatch->participant1_id ? (int) $lockedMatch->participant1_id : null;
            $participant2Id = $lockedMatch->participant2_id ? (int) $lockedMatch->participant2_id : null;

            $winnerPlayerId = $this->resolveWinner(
                result: $result,
                winnerFromPayload: $winnerFromPayload,
                participant1Id: $participant1Id,
                participant2Id: $participant2Id
            );

            $loserPlayerId = $this->resolveLoser(
                winnerPlayerId: $winnerPlayerId,
                participant1Id: $participant1Id,
                participant2Id: $participant2Id
            );

            $lockedMatch->result = $result;
            $lockedMatch->winner_player_id = $winnerPlayerId;
            $lockedMatch->participant1_score = $payload['participant1_score'] ?? $lockedMatch->participant1_score;
            $lockedMatch->participant2_score = $payload['participant2_score'] ?? $lockedMatch->participant2_score;
            $lockedMatch->status = 'completed';
            $lockedMatch->finished_at = now();
            $lockedMatch->save();

            if ($winnerPlayerId && $lockedMatch->next_match_id) {
                $nextMatchPropagation = $this->resolveNextMatchPropagation(
                    tournament: $tournament,
                    match: $lockedMatch,
                    winnerPlayerId: $winnerPlayerId
                );

                if ($nextMatchPropagation['assign_reset_participants']) {
                    $this->assignPlayersToNextMatch(
                        tournamentId: (int) $tournament->id,
                        nextMatchId: (int) $lockedMatch->next_match_id,
                        playerIds: array_values(array_filter([
                            $participant1Id,
                            $participant2Id,
                        ]))
                    );
                } elseif ($nextMatchPropagation['assign_winner']) {
                    $this->assignPlayerToNextMatch(
                        tournamentId: (int) $tournament->id,
                        nextMatchId: (int) $lockedMatch->next_match_id,
                        playerId: $winnerPlayerId
                    );
                }
            }

            if ($loserPlayerId && $lockedMatch->loser_next_match_id) {
                $this->assignPlayerToNextMatch(
                    tournamentId: (int) $tournament->id,
                    nextMatchId: (int) $lockedMatch->loser_next_match_id,
                    playerId: $loserPlayerId
                );
            }

            if ($loserPlayerId) {
                $this->assignSingleEliminationLoserToPlacementMatch(
                    tournament: $tournament,
                    match: $lockedMatch,
                    loserPlayerId: $loserPlayerId
                );
            }

            $this->syncStandingsForSupportedModes($tournament, $lockedMatch);
            $this->autoAdvanceSwissRoundIfComplete($tournament, $lockedMatch);

            return TournamentMatch::query()
                ->with(['round', 'station', 'participant1', 'participant2', 'winnerPlayer', 'nextMatch', 'loserNextMatch'])
                ->findOrFail($lockedMatch->id);
        });
    }

    private function autoAdvanceSwissRoundIfComplete(Tournament $tournament, TournamentMatch $match): void
    {
        $round = $match->round;
        if (! $round instanceof TournamentRound) {
            return;
        }

        if ($this->normalizeFormatKey($round->bracket_type) !== 'swiss') {
            return;
        }

        if ($tournament->status !== 'ongoing') {
            return;
        }

        $hasIncomplete = TournamentMatch::query()
            ->where('round_id', $round->id)
            ->where('status', '!=', 'completed')
            ->exists();

        if ($hasIncomplete) {
            return;
        }

        if ($round->group_number === null) {
            try {
                $this->generateSwissRoundService->handle($tournament->loadMissing('format'));
            } catch (ValidationException) {
                // Round limit reached or another soft guard — expected, nothing to do.
            } catch (Throwable) {
                // Auto-advance must never surface errors on the match-report path.
            }

            return;
        }

        $this->autoAdvanceDoubleStageGroupSwissIfAllGroupsComplete($tournament);
    }

    private function autoAdvanceDoubleStageGroupSwissIfAllGroupsComplete(Tournament $tournament): void
    {
        $groupNumbers = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'active')
            ->whereNotNull('group_number')
            ->distinct()
            ->pluck('group_number')
            ->map(static fn (mixed $value): int => (int) $value)
            ->all();

        if ($groupNumbers === []) {
            return;
        }

        foreach ($groupNumbers as $groupNumber) {
            $latestRound = TournamentRound::query()
                ->where('tournament_id', $tournament->id)
                ->where('group_number', $groupNumber)
                ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
                ->orderByDesc('round_number')
                ->orderByDesc('id')
                ->first();

            if (! $latestRound instanceof TournamentRound) {
                return;
            }

            $hasIncomplete = TournamentMatch::query()
                ->where('round_id', $latestRound->id)
                ->where('status', '!=', 'completed')
                ->exists();

            if ($hasIncomplete) {
                return;
            }
        }

        try {
            $this->generateDoubleStageGroupSwissRoundService->handle(
                $tournament->loadMissing(['type', 'doubleStageSettings.groupStageFormat'])
            );
        } catch (ValidationException) {
            // All groups at Swiss round limit — finals can now be triggered manually.
        } catch (Throwable) {
            // Auto-advance must never surface errors on the match-report path.
        }
    }

    private function resolveWinner(
        string $result,
        ?int $winnerFromPayload,
        ?int $participant1Id,
        ?int $participant2Id
    ): ?int {
        $winnerFromResult = match ($result) {
            'p1' => $participant1Id,
            'p2' => $participant2Id,
            'draw' => null,
            'bye' => $winnerFromPayload ?? $participant1Id ?? $participant2Id,
            default => null,
        };

        if (! in_array($result, ['p1', 'p2', 'draw', 'bye'], true)) {
            throw ValidationException::withMessages([
                'result' => ['Invalid match result value.'],
            ]);
        }

        if (in_array($result, ['p1', 'p2'], true) && ! $winnerFromResult) {
            throw ValidationException::withMessages([
                'result' => ['Result requires corresponding participant slot to be present.'],
            ]);
        }

        if ($result === 'draw' && $winnerFromPayload !== null) {
            throw ValidationException::withMessages([
                'winner_player_id' => ['Winner must be null when result is draw.'],
            ]);
        }

        if ($winnerFromPayload !== null && $winnerFromResult !== null && $winnerFromPayload !== $winnerFromResult) {
            throw ValidationException::withMessages([
                'winner_player_id' => ['Winner does not match result/participant slots.'],
            ]);
        }

        $winner = $winnerFromPayload ?? $winnerFromResult;

        if ($winner !== null && ! in_array($winner, array_filter([$participant1Id, $participant2Id]), true)) {
            throw ValidationException::withMessages([
                'winner_player_id' => ['Winner must be one of the match participants.'],
            ]);
        }

        return $winner;
    }

    private function resolveLoser(?int $winnerPlayerId, ?int $participant1Id, ?int $participant2Id): ?int
    {
        if ($winnerPlayerId === null || $participant1Id === null || $participant2Id === null) {
            return null;
        }

        return $winnerPlayerId === $participant1Id ? $participant2Id : $participant1Id;
    }

    private function assignPlayerToNextMatch(int $tournamentId, int $nextMatchId, int $playerId): void
    {
        $nextMatch = TournamentMatch::query()
            ->where('id', $nextMatchId)
            ->where('tournament_id', $tournamentId)
            ->lockForUpdate()
            ->first();

        if (! $nextMatch) {
            return;
        }

        if ((int) ($nextMatch->participant1_id ?? 0) === $playerId || (int) ($nextMatch->participant2_id ?? 0) === $playerId) {
            return;
        }

        if ($nextMatch->participant1_id === null) {
            $nextMatch->participant1_id = $playerId;
            $nextMatch->save();

            return;
        }

        if ($nextMatch->participant2_id === null) {
            $nextMatch->participant2_id = $playerId;
            $nextMatch->save();
        }
    }

    /**
     * @param  array<int, int>  $playerIds
     */
    private function assignPlayersToNextMatch(int $tournamentId, int $nextMatchId, array $playerIds): void
    {
        foreach ($playerIds as $playerId) {
            $this->assignPlayerToNextMatch($tournamentId, $nextMatchId, $playerId);
        }
    }

    /**
     * @return array{assign_winner: bool, assign_reset_participants: bool}
     */
    private function resolveNextMatchPropagation(
        Tournament $tournament,
        TournamentMatch $match,
        int $winnerPlayerId
    ): array {
        $default = [
            'assign_winner' => true,
            'assign_reset_participants' => false,
        ];

        if (! $match->next_match_id) {
            return $default;
        }

        if ($this->normalizeFormatKey($match->round?->bracket_type) !== 'double_elimination') {
            return $default;
        }

        $grandFinalsMode = $this->resolveGrandFinalsMode($tournament);
        if ($grandFinalsMode !== 'reset') {
            return $default;
        }

        $originByPlayer = $this->resolveParticipantOriginsForMatch($match);
        if (! $this->isGrandFinalMatch($match, $originByPlayer)) {
            return $default;
        }

        $winnerOrigin = $originByPlayer[$winnerPlayerId] ?? null;

        if ($winnerOrigin === 'lower') {
            return [
                'assign_winner' => false,
                'assign_reset_participants' => true,
            ];
        }

        return [
            'assign_winner' => false,
            'assign_reset_participants' => false,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function resolveParticipantOriginsForMatch(TournamentMatch $match): array
    {
        $origins = [];

        $previousMatches = TournamentMatch::query()
            ->where('tournament_id', $match->tournament_id)
            ->where(function (Builder $query) use ($match): void {
                $query->where('next_match_id', $match->id)
                    ->orWhere('loser_next_match_id', $match->id);
            })
            ->with('round:id,bracket')
            ->get();

        foreach ($previousMatches as $previousMatch) {
            $origin = $this->normalizeBracketKey($previousMatch->round?->bracket);
            if ($origin === null) {
                continue;
            }

            if ((int) $previousMatch->next_match_id === (int) $match->id && $previousMatch->winner_player_id) {
                $origins[(int) $previousMatch->winner_player_id] = $origin;
            }

            if ((int) $previousMatch->loser_next_match_id === (int) $match->id) {
                $loser = $this->resolveLoser(
                    winnerPlayerId: $previousMatch->winner_player_id ? (int) $previousMatch->winner_player_id : null,
                    participant1Id: $previousMatch->participant1_id ? (int) $previousMatch->participant1_id : null,
                    participant2Id: $previousMatch->participant2_id ? (int) $previousMatch->participant2_id : null
                );

                if ($loser) {
                    $origins[$loser] = $origin;
                }
            }
        }

        return $origins;
    }

    /**
     * @param  array<int, string>  $originByPlayer
     */
    private function isGrandFinalMatch(TournamentMatch $match, array $originByPlayer): bool
    {
        if ($this->normalizeBracketKey($match->round?->bracket) === 'lower') {
            return false;
        }

        $values = collect($originByPlayer)->values();

        return $values->contains('upper') && $values->contains('lower');
    }

    private function assignSingleEliminationLoserToPlacementMatch(
        Tournament $tournament,
        TournamentMatch $match,
        int $loserPlayerId
    ): void {
        if (! $tournament->has_placement_matches) {
            return;
        }

        $roundType = $this->normalizeFormatKey($match->round?->bracket_type);
        if (! in_array($roundType, ['single', 'single_elimination'], true)) {
            return;
        }

        $roundNumber = $match->round?->round_number ? (int) $match->round->round_number : null;
        if (! $roundNumber) {
            return;
        }

        $finalRoundNumber = (int) TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->max('round_number');

        if (! $finalRoundNumber || $roundNumber >= $finalRoundNumber) {
            return;
        }

        $roundOffset = $finalRoundNumber - $roundNumber;
        if ($roundOffset <= 0) {
            return;
        }

        $participantCount = $this->resolveEliminationParticipantCount($tournament);
        if ($participantCount < 4) {
            return;
        }

        $placementStart = max(3, (int) ($tournament->placement_match_start ?? 3));
        $rangeStart = (2 ** $roundOffset) + 1;
        $rangeEnd = 2 ** ($roundOffset + 1);
        $maxPlacement = min(15, $participantCount - 1, $rangeEnd);
        $effectiveStart = max($placementStart, $rangeStart);

        if ($effectiveStart > $maxPlacement) {
            return;
        }

        $this->ensurePlacementMatchesExist(
            tournament: $tournament,
            finalRoundNumber: $finalRoundNumber,
            startPlacement: $effectiveStart,
            maxPlacement: $maxPlacement,
            participantCount: $participantCount
        );

        $placementMatches = $this->resolvePlacementMatchesInRange(
            tournamentId: (int) $tournament->id,
            startPlacement: $effectiveStart,
            maxPlacement: $maxPlacement
        );

        foreach ($placementMatches as $placementMatch) {
            if ((int) ($placementMatch->participant1_id ?? 0) === $loserPlayerId
                || (int) ($placementMatch->participant2_id ?? 0) === $loserPlayerId) {
                return;
            }

            if ($placementMatch->participant1_id !== null && $placementMatch->participant2_id !== null) {
                continue;
            }

            $this->assignPlayerToNextMatch(
                tournamentId: (int) $tournament->id,
                nextMatchId: (int) $placementMatch->id,
                playerId: $loserPlayerId
            );

            return;
        }
    }

    /**
     * Number of real players competing in the single-elimination bracket, used to
     * size the placement-match ladder. For a plain single-elimination tournament this
     * is the roster. For a double-stage (group stage → single-elimination finals)
     * tournament, only the players who advanced into the finals bracket can ever
     * produce losers for its placement matches — using the full group-stage roster
     * over-sizes the ladder and generates placement matches whose bye feeders leave
     * them stuck at "TBD" forever. Byes count as one advancing player.
     */
    private function resolveEliminationParticipantCount(Tournament $tournament): int
    {
        $rosterCount = (int) $tournament->players()->count();

        $hasGroupStage = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotNull('group_number')
            ->exists();

        if (! $hasGroupStage) {
            return $rosterCount;
        }

        $firstFinalsRound = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->whereIn('bracket_type', ['single', 'single_elimination'])
            ->orderBy('round_number')
            ->first();

        if (! $firstFinalsRound) {
            return $rosterCount;
        }

        $entrants = (int) TournamentMatch::query()
            ->where('round_id', $firstFinalsRound->id)
            ->whereNull('placement_match_for')
            ->get(['is_bye'])
            ->sum(fn (TournamentMatch $match): int => $match->is_bye ? 1 : 2);

        return $entrants > 0 ? $entrants : $rosterCount;
    }

    private function ensurePlacementMatchesExist(
        Tournament $tournament,
        int $finalRoundNumber,
        int $startPlacement,
        int $maxPlacement,
        int $participantCount
    ): void {
        $finalRound = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->where('round_number', $finalRoundNumber)
            ->lockForUpdate()
            ->first();

        if (! $finalRound) {
            return;
        }

        $matchNumber = (int) (TournamentMatch::query()
            ->where('round_id', $finalRound->id)
            ->lockForUpdate()
            ->max('match_number') ?? 0);

        for ($placement = $startPlacement; $placement <= $maxPlacement; $placement += 2) {
            if ($participantCount < ($placement + 1)) {
                break;
            }

            $exists = TournamentMatch::query()
                ->where('tournament_id', $tournament->id)
                ->where('placement_match_for', $placement)
                ->lockForUpdate()
                ->exists();

            if ($exists) {
                continue;
            }

            $matchNumber++;

            TournamentMatch::query()->create([
                'tournament_id' => $tournament->id,
                'round_id' => $finalRound->id,
                'match_number' => $matchNumber,
                'placement_match_for' => $placement,
                'status' => 'pending',
            ]);
        }
    }

    private function resolvePlacementMatchesInRange(int $tournamentId, int $startPlacement, int $maxPlacement)
    {
        return TournamentMatch::query()
            ->where('tournament_id', $tournamentId)
            ->whereNotNull('placement_match_for')
            ->where('placement_match_for', '>=', $startPlacement)
            ->where('placement_match_for', '<=', $maxPlacement)
            ->orderBy('placement_match_for')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function resolveGrandFinalsMode(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('doubleElimSettings')) {
            return $this->normalizeFormatKey($tournament->doubleElimSettings?->grand_finals_mode);
        }

        $value = $tournament->doubleElimSettings()->value('grand_finals_mode');

        return $this->normalizeFormatKey(is_string($value) ? $value : null);
    }

    private function normalizeBracketKey(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $normalized = strtolower(trim($value));

        return $normalized === 'upper' || $normalized === 'lower'
            ? $normalized
            : null;
    }

    private function assertDrawAllowedForContext(
        string $result,
        ?string $tournamentFormatKey,
        ?string $roundBracketType
    ): void {
        if ($result !== 'draw') {
            return;
        }

        $drawAllowedTypes = ['swiss', 'round_robin'];
        if (in_array($roundBracketType, $drawAllowedTypes, true)) {
            return;
        }

        $eliminationTypes = ['single_elimination', 'double_elimination', 'single', 'double'];
        if (in_array($roundBracketType, $eliminationTypes, true)) {
            throw ValidationException::withMessages([
                'result' => ['Draw is not allowed for elimination matches.'],
            ]);
        }

        if (in_array($tournamentFormatKey, $drawAllowedTypes, true)) {
            return;
        }

        throw ValidationException::withMessages([
            'result' => ['Draw is not allowed for elimination or unresolved bracket contexts.'],
        ]);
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

        return $normalized ?: null;
    }

    private function syncStandingsForSupportedModes(Tournament $tournament, TournamentMatch $match): void
    {
        $mode = $this->normalizeFormatKey($match->round?->bracket_type);

        if (! in_array($mode, ['swiss', 'round_robin', 'single_elimination', 'double_elimination'], true)) {
            return;
        }

        $groupNumber = $match->round?->group_number !== null
            ? (int) $match->round->group_number
            : null;

        $this->standingsService->syncTournamentPlayerStats($tournament, $mode, $groupNumber);
    }
}
