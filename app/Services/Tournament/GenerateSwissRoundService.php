<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GenerateSwissRoundService
{
    /**
     * @return array{round: TournamentRound, matches: Collection<int, TournamentMatch>, meta: array<string, int|null>}
     */
    public function handle(Tournament $tournament): array
    {
        $tournamentFormat = $this->resolveTournamentFormatKey($tournament);
        if ($tournamentFormat !== 'swiss') {
            throw ValidationException::withMessages([
                'format' => ['Swiss round generation is only available for swiss tournaments.'],
            ]);
        }

        if ($tournament->status !== 'ongoing') {
            throw ValidationException::withMessages([
                'tournament_status' => ['Swiss rounds can only be generated while the tournament is ongoing.'],
            ]);
        }

        return DB::transaction(function () use ($tournament): array {
            $latestSwissRound = TournamentRound::query()
                ->where('tournament_id', $tournament->id)
                ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
                ->orderByDesc('round_number')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($latestSwissRound && $this->roundHasIncompleteMatches($latestSwissRound)) {
                throw ValidationException::withMessages([
                    'round' => ['Cannot generate the next swiss round until the current round is complete.'],
                ]);
            }

            $players = $this->resolveSwissPlayers($tournament);
            if ($players->count() < 2) {
                throw ValidationException::withMessages([
                    'players' => ['At least two active players are required to generate a swiss round.'],
                ]);
            }

            $historicalPairs = $this->resolveHistoricalSwissPairs($tournament);

            $byePlayerId = null;
            if ($players->count() % 2 === 1) {
                $byePlayerId = $this->resolveByePlayerId($tournament, $players);
                $players = $players->reject(fn (int $playerId): bool => $playerId === $byePlayerId)->values();
            }

            $pairings = $this->buildNonRematchPairs($players->all(), $historicalPairs);
            if ($pairings === null) {
                throw ValidationException::withMessages([
                    'pairing' => ['Unable to generate non-rematch swiss pairings for this round.'],
                ]);
            }

            $round = TournamentRound::query()->create([
                'tournament_id' => $tournament->id,
                'round_number' => $latestSwissRound ? ((int) $latestSwissRound->round_number + 1) : 1,
                'bracket' => 'upper',
                'bracket_type' => 'swiss',
            ]);

            $createdMatches = new EloquentCollection();
            $matchNumber = 1;

            foreach ($pairings as [$participant1Id, $participant2Id]) {
                $createdMatches->push(TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_id' => $round->id,
                    'participant1_id' => $participant1Id,
                    'participant2_id' => $participant2Id,
                    'match_number' => $matchNumber++,
                    'status' => 'pending',
                ]));
            }

            if ($byePlayerId !== null) {
                $createdMatches->push(TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'round_id' => $round->id,
                    'participant1_id' => $byePlayerId,
                    'participant2_id' => null,
                    'winner_player_id' => $byePlayerId,
                    'result' => 'bye',
                    'is_bye' => true,
                    'match_number' => $matchNumber,
                    'status' => 'completed',
                    'finished_at' => now(),
                ]));
            }

            $createdMatches->load(['round', 'participant1', 'participant2', 'winnerPlayer']);
            $round->loadCount('matches');

            return [
                'round' => $round,
                'matches' => $createdMatches,
                'meta' => [
                    'pairings_count' => count($pairings),
                    'bye_player_id' => $byePlayerId,
                ],
            ];
        });
    }

    private function roundHasIncompleteMatches(TournamentRound $round): bool
    {
        return TournamentMatch::query()
            ->where('round_id', $round->id)
            ->where('status', '!=', 'completed')
            ->exists();
    }

    /**
     * @return Collection<int, int>
     */
    private function resolveSwissPlayers(Tournament $tournament): Collection
    {
        return $tournament->players()
            ->where('status', 'active')
            ->orderByDesc('score')
            ->orderByDesc('wins')
            ->orderBy('id')
            ->pluck('id');
    }

    /**
     * @return array<string, true>
     */
    private function resolveHistoricalSwissPairs(Tournament $tournament): array
    {
        $pairs = [];

        TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->whereHas('round', function (Builder $query): void {
                $query->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss']);
            })
            ->select(['id', 'participant1_id', 'participant2_id'])
            ->orderBy('id')
            ->chunkById(500, function (Collection $chunk) use (&$pairs): void {
                foreach ($chunk as $match) {
                    $key = $this->pairKey((int) $match->participant1_id, (int) $match->participant2_id);
                    $pairs[$key] = true;
                }
            });

        return $pairs;
    }

    private function resolveByePlayerId(Tournament $tournament, Collection $orderedPlayerIds): int
    {
        $eligible = $orderedPlayerIds->reverse()->values();

        foreach ($eligible as $playerId) {
            $hasBye = TournamentMatch::query()
                ->where('tournament_id', $tournament->id)
                ->where('participant1_id', $playerId)
                ->where(function (Builder $query): void {
                    $query->where('is_bye', true)
                        ->orWhere('result', 'bye');
                })
                ->whereHas('round', function (Builder $query): void {
                    $query->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss']);
                })
                ->exists();

            if (! $hasBye) {
                return (int) $playerId;
            }
        }

        return (int) $eligible->last();
    }

    /**
     * @param  array<int, int>  $playerIds
     * @param  array<string, true>  $blockedPairs
     * @return array<int, array{0: int, 1: int}>|null
     */
    private function buildNonRematchPairs(array $playerIds, array $blockedPairs): ?array
    {
        if ($playerIds === []) {
            return [];
        }

        $first = array_shift($playerIds);
        if ($first === null) {
            return [];
        }

        foreach ($playerIds as $idx => $candidate) {
            if (isset($blockedPairs[$this->pairKey($first, $candidate)])) {
                continue;
            }

            $remaining = $playerIds;
            unset($remaining[$idx]);
            $remaining = array_values($remaining);

            $tail = $this->buildNonRematchPairs($remaining, $blockedPairs);
            if ($tail !== null) {
                array_unshift($tail, [$first, $candidate]);

                return $tail;
            }
        }

        return null;
    }

    private function pairKey(int $a, int $b): string
    {
        return $a < $b ? "{$a}:{$b}" : "{$b}:{$a}";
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
}
