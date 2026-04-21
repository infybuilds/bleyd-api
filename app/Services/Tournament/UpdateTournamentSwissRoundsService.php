<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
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

            $settings = TournamentSwissSetting::query()
                ->where('tournament_id', $lockedTournament->id)
                ->lockForUpdate()
                ->first();
            $config = $this->swissRoundsConfigService->resolve($lockedTournament, $settings);

            if ($requestedTotalRounds < $config['locked_minimum_total_rounds']) {
                $lockedMin = $config['locked_minimum_total_rounds'];
                $highestScored = $lockedMin - 1;
                $message = $highestScored >= $config['initial_total_rounds']
                    ? "Round count cannot be set to {$requestedTotalRounds} - scores have already been entered up to round {$highestScored}. The total must be greater than {$highestScored}."
                    : "Round count cannot be reduced below the baseline of {$lockedMin}.";
                throw ValidationException::withMessages(['total_rounds' => [$message]]);
            }

            if ($requestedTotalRounds > $config['maximum_total_rounds']) {
                throw ValidationException::withMessages([
                    'total_rounds' => ["Swiss rounds cannot exceed {$config['maximum_total_rounds']} for this tournament."],
                ]);
            }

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
