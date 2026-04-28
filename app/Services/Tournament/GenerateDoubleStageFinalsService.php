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

class GenerateDoubleStageFinalsService
{
    public function __construct(
        private readonly EliminationBracketService $eliminationBracketService,
        private readonly SwissRoundsConfigService $swissRoundsConfigService,
        private readonly GenerateDoubleStageGroupSwissRoundService $generateDoubleStageGroupSwissRoundService,
    ) {}

    /**
     * @return array{
     *     rounds: EloquentCollection<int, TournamentRound>,
     *     matches: EloquentCollection<int, TournamentMatch>,
     *     meta: array<string, mixed>
     * }
     */
    public function handle(Tournament $tournament): array
    {
        if ($this->resolveTournamentTypeKey($tournament) !== 'double_stage') {
            throw ValidationException::withMessages([
                'type' => ['Finals generation is only available for double-stage tournaments.'],
            ]);
        }

        if ($tournament->status !== 'ongoing') {
            throw ValidationException::withMessages([
                'tournament_status' => ['Double-stage finals can only be generated while the tournament is ongoing.'],
            ]);
        }

        $finalsBracketType = $this->resolveFinalsBracketType($tournament);
        if ($finalsBracketType === null) {
            throw ValidationException::withMessages([
                'format' => ['Double-stage finals format must be single_elimination or double_elimination.'],
            ]);
        }

        return DB::transaction(function () use ($tournament, $finalsBracketType): array {
            $tournament = Tournament::query()
                ->whereKey($tournament->id)
                ->with('doubleStageSettings')
                ->lockForUpdate()
                ->firstOrFail();

            $settings = $tournament->doubleStageSettings;
            if (! $settings) {
                throw ValidationException::withMessages([
                    'settings' => ['Double-stage settings are required before generating finals.'],
                ]);
            }

            $groupStageRounds = TournamentRound::query()
                ->where('tournament_id', $tournament->id)
                ->whereNotNull('group_number')
                ->whereRaw(
                    "LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) in (?, ?)",
                    ['swiss', 'round_robin']
                )
                ->lockForUpdate()
                ->get(['id']);

            if ($groupStageRounds->isEmpty()) {
                throw ValidationException::withMessages([
                    'group_stage' => ['Group-stage rounds must exist before finals can be generated.'],
                ]);
            }

            $groupRoundIds = $groupStageRounds->pluck('id');

            $hasIncompleteGroupStage = TournamentMatch::query()
                ->where('tournament_id', $tournament->id)
                ->whereIn('round_id', $groupRoundIds)
                ->where('status', '!=', 'completed')
                ->whereNotNull('participant1_id')
                ->whereNotNull('participant2_id')
                ->exists();

            if ($hasIncompleteGroupStage) {
                throw ValidationException::withMessages([
                    'group_stage' => ['Cannot generate finals until all group-stage playable matches are complete.'],
                ]);
            }

            $this->assertSwissGroupsCompletedRequiredRounds($tournament);

            $existingFinalsRound = TournamentRound::query()
                ->where('tournament_id', $tournament->id)
                ->whereNull('group_number')
                ->whereRaw(
                    "LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?",
                    [$finalsBracketType]
                )
                ->lockForUpdate()
                ->exists();

            if ($existingFinalsRound) {
                throw ValidationException::withMessages([
                    'finals' => ['Finals rounds have already been generated for this tournament.'],
                ]);
            }

            $finalists = $this->resolveFinalists(
                tournament: $tournament,
                advancePerGroup: max(1, (int) $settings->advance_per_group)
            );

            if ($finalists->count() < 2) {
                throw ValidationException::withMessages([
                    'players' => ['At least two finalists are required to generate finals.'],
                ]);
            }

            $seededFinalistIds = $finalists
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->values()
                ->all();

            $roundNumberOffset = (int) TournamentRound::query()
                ->where('tournament_id', $tournament->id)
                ->lockForUpdate()
                ->max('round_number');

            $generated = $this->eliminationBracketService->generate(
                tournament: $tournament,
                seededPlayerIds: $seededFinalistIds,
                bracketType: $finalsBracketType,
                roundNumberOffset: $roundNumberOffset,
            );

            return [
                'rounds' => $generated['rounds'],
                'matches' => $generated['matches'],
                'meta' => [
                    'finalists_count' => $finalists->count(),
                    'finals_bracket_type' => $finalsBracketType,
                    'bracket_size' => $generated['meta']['bracket_size'] ?? null,
                    'upper_rounds' => $generated['meta']['upper_rounds'] ?? null,
                    'lower_rounds' => $generated['meta']['lower_rounds'] ?? null,
                    'rounds_created' => $generated['meta']['rounds_created'] ?? null,
                    'matches_created' => $generated['meta']['matches_created'] ?? null,
                ],
            ];
        });
    }

    /**
     * @return Collection<int, TournamentPlayer>
     */
    private function resolveFinalists(Tournament $tournament, int $advancePerGroup): Collection
    {
        $players = $tournament->players()
            ->where('status', 'active')
            ->whereNotNull('group_number')
            ->whereNotNull('final_rank')
            ->orderBy('group_number')
            ->orderBy('final_rank')
            ->orderByDesc('score')
            ->orderByDesc('wins')
            ->orderBy('id')
            ->get();

        return $players
            ->groupBy('group_number')
            ->sortKeys()
            ->flatMap(function (Collection $groupPlayers) use ($advancePerGroup): Collection {
                return $groupPlayers
                    ->sort(function (TournamentPlayer $a, TournamentPlayer $b): int {
                        $rankCompare = ((int) $a->final_rank) <=> ((int) $b->final_rank);
                        if ($rankCompare !== 0) {
                            return $rankCompare;
                        }

                        $scoreCompare = ((float) ($b->score ?? 0.0)) <=> ((float) ($a->score ?? 0.0));
                        if ($scoreCompare !== 0) {
                            return $scoreCompare;
                        }

                        $winsCompare = ((int) $b->wins) <=> ((int) $a->wins);
                        if ($winsCompare !== 0) {
                            return $winsCompare;
                        }

                        return ((int) $a->id) <=> ((int) $b->id);
                    })
                    ->take($advancePerGroup);
            })
            ->values()
            ->sort(function (TournamentPlayer $a, TournamentPlayer $b): int {
                $rankCompare = ((int) $a->final_rank) <=> ((int) $b->final_rank);
                if ($rankCompare !== 0) {
                    return $rankCompare;
                }

                $groupCompare = ((int) ($a->group_number ?? 0)) <=> ((int) ($b->group_number ?? 0));
                if ($groupCompare !== 0) {
                    return $groupCompare;
                }

                return ((int) $a->id) <=> ((int) $b->id);
            })
            ->values();
    }

    private function assertSwissGroupsCompletedRequiredRounds(Tournament $tournament): void
    {
        $groupStageFormatKey = $this->resolveDoubleStageGroupStageFormatKey($tournament);
        if ($groupStageFormatKey !== 'swiss') {
            return;
        }

        $configuredTotalRounds = $this->swissRoundsConfigService->resolve($tournament)['total_rounds'];

        $groupNumbers = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', 'active')
            ->whereNotNull('group_number')
            ->distinct()
            ->pluck('group_number')
            ->map(static fn (mixed $value): int => (int) $value)
            ->all();

        foreach ($groupNumbers as $groupNumber) {
            $groupPlayerCount = (int) TournamentPlayer::query()
                ->where('tournament_id', $tournament->id)
                ->where('status', 'active')
                ->where('group_number', $groupNumber)
                ->count();

            if ($groupPlayerCount < 2) {
                continue;
            }

            $playedRounds = (int) TournamentRound::query()
                ->where('tournament_id', $tournament->id)
                ->where('group_number', $groupNumber)
                ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
                ->count();

            if (
                $playedRounds < $configuredTotalRounds
                && $this->generateDoubleStageGroupSwissRoundService->canGenerateAnotherRoundForGroup(
                    $tournament,
                    $groupNumber,
                )
            ) {
                throw ValidationException::withMessages([
                    'group_stage' => ["Group {$groupNumber} has not completed all configured Swiss rounds."],
                ]);
            }
        }
    }

    private function resolveDoubleStageGroupStageFormatKey(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('doubleStageSettings') && $tournament->doubleStageSettings) {
            $groupStageFormat = $tournament->doubleStageSettings->relationLoaded('groupStageFormat')
                ? $tournament->doubleStageSettings->groupStageFormat
                : $tournament->doubleStageSettings->groupStageFormat()->first();

            return $this->normalizeTypeOrFormatKey($groupStageFormat?->name);
        }

        $settings = $tournament->doubleStageSettings()->with('groupStageFormat')->first();

        return $this->normalizeTypeOrFormatKey($settings?->groupStageFormat?->name);
    }

    private function resolveFinalsBracketType(Tournament $tournament): ?string
    {
        $formatKey = $this->resolveTournamentFormatKey($tournament);

        return match ($formatKey) {
            'single', 'single_elimination' => 'single_elimination',
            'double', 'double_elimination' => 'double_elimination',
            default => null,
        };
    }

    private function resolveTournamentTypeKey(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('type')) {
            return $this->normalizeTypeOrFormatKey($tournament->type?->name);
        }

        $name = $tournament->type()->value('name');

        return $this->normalizeTypeOrFormatKey(is_string($name) ? $name : null);
    }

    private function resolveTournamentFormatKey(Tournament $tournament): ?string
    {
        if ($tournament->relationLoaded('format')) {
            return $this->normalizeTypeOrFormatKey($tournament->format?->name);
        }

        $name = $tournament->format()->value('name');

        return $this->normalizeTypeOrFormatKey(is_string($name) ? $name : null);
    }

    private function normalizeTypeOrFormatKey(?string $value): ?string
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
