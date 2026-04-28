<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use App\Models\TournamentSwissSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateTournamentSwissRoundsService
{
    public function __construct(
        private readonly SwissRoundsConfigService $swissRoundsConfigService,
    ) {}

    public function handle(Tournament $tournament, int $requestedTotalRounds): Tournament
    {
        return DB::transaction(function () use ($tournament, $requestedTotalRounds): Tournament {
            $lockedTournament = Tournament::query()
                ->whereKey($tournament->id)
                ->with(['format', 'type', 'swissSettings', 'doubleStageSettings.groupStageFormat'])
                ->lockForUpdate()
                ->firstOrFail();

            $formatKey = $this->resolveTournamentFormatKey($lockedTournament);
            $typeKey = $this->resolveTournamentTypeKey($lockedTournament);
            $groupStageFormatKey = $this->resolveDoubleStageGroupStageFormatKey($lockedTournament);
            $isSwissEditable = $formatKey === 'swiss'
                || ($typeKey === 'double_stage' && $groupStageFormatKey === 'swiss');

            if (! $isSwissEditable) {
                throw ValidationException::withMessages([
                    'format' => ['Swiss round editing is only available for swiss tournaments and double-stage tournaments with a swiss group stage.'],
                ]);
            }

            if ($typeKey === 'double_stage' && $this->doubleStageFinalsExist($lockedTournament)) {
                throw ValidationException::withMessages([
                    'total_rounds' => ['Swiss rounds cannot be edited after the final stage has been generated.'],
                ]);
            }

            $settings = TournamentSwissSetting::query()
                ->where('tournament_id', $lockedTournament->id)
                ->lockForUpdate()
                ->first();
            $config = $this->swissRoundsConfigService->resolve($lockedTournament, $settings);

            if ($requestedTotalRounds < $config['locked_minimum_total_rounds']) {
                $lockedMin = $config['locked_minimum_total_rounds'];
                $highestScored = $lockedMin > $config['initial_total_rounds'] ? $lockedMin : 0;
                $message = $highestScored > 0
                    ? "Round count cannot be set to {$requestedTotalRounds} - scores have been entered through round {$highestScored}. The total must be at least {$highestScored}."
                    : "Round count cannot be reduced below the baseline of {$lockedMin}.";
                throw ValidationException::withMessages(['total_rounds' => [$message]]);
            }

            if ($requestedTotalRounds > $config['maximum_total_rounds']) {
                throw ValidationException::withMessages([
                    'total_rounds' => ["Swiss rounds cannot exceed {$config['maximum_total_rounds']} for this tournament."],
                ]);
            }

            $this->cleanupTrailingEmptySwissRounds($lockedTournament, $requestedTotalRounds);

            TournamentSwissSetting::query()->updateOrCreate(
                ['tournament_id' => (int) $lockedTournament->id],
                [
                    'points_match_win' => $settings?->points_match_win ?? 1.0,
                    'points_match_tie' => $settings?->points_match_tie ?? 0.5,
                    'points_game_win' => $settings?->points_game_win ?? 0.0,
                    'points_game_tie' => $settings?->points_game_tie ?? 0.0,
                    'points_bye' => $settings?->points_bye ?? 1.0,
                    'total_rounds' => $requestedTotalRounds,
                    'initial_total_rounds' => $config['initial_total_rounds'],
                ]
            );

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

            return $lockedTournament;
        });
    }

    private function doubleStageFinalsExist(Tournament $tournament): bool
    {
        return TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->lockForUpdate()
            ->exists();
    }

    private function cleanupTrailingEmptySwissRounds(Tournament $tournament, int $requestedTotalRounds): void
    {
        $trailingRounds = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
            ->where('round_number', '>', $requestedTotalRounds)
            ->lockForUpdate()
            ->get();

        foreach ($trailingRounds as $trailingRound) {
            $hasScoredMatch = TournamentMatch::query()
                ->where('round_id', $trailingRound->id)
                ->where(function ($query): void {
                    $query->whereNotNull('participant1_score')
                        ->orWhereNotNull('participant2_score');
                })
                ->exists();

            if ($hasScoredMatch) {
                throw ValidationException::withMessages([
                    'total_rounds' => ["Cannot reduce total rounds — round {$trailingRound->round_number} already has scores entered."],
                ]);
            }

            TournamentMatch::query()
                ->where('round_id', $trailingRound->id)
                ->delete();

            $trailingRound->delete();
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
            $settings = $tournament->doubleStageSettings;
            $groupStageFormat = $settings->relationLoaded('groupStageFormat')
                ? $settings->groupStageFormat
                : $settings->groupStageFormat()->first();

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

        return $normalized ?: null;
    }
}
