<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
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
                ->with(['format', 'swissSettings'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->resolveTournamentFormatKey($lockedTournament) !== 'swiss') {
                throw ValidationException::withMessages([
                    'format' => ['Swiss round editing is only available for swiss tournaments.'],
                ]);
            }

            $settings = TournamentSwissSetting::query()
                ->where('tournament_id', $lockedTournament->id)
                ->lockForUpdate()
                ->first();
            $config = $this->swissRoundsConfigService->resolve($lockedTournament, $settings);
            $highestExistingRound = $this->resolveHighestSwissRoundNumber($lockedTournament);

            if ($requestedTotalRounds < $config['total_rounds']) {
                if ($requestedTotalRounds < $highestExistingRound) {
                    throw ValidationException::withMessages([
                        'total_rounds' => ["Swiss rounds cannot be reduced below round {$highestExistingRound} because that round already exists."],
                    ]);
                }

                throw ValidationException::withMessages([
                    'total_rounds' => ['Swiss rounds can only be increased after the tournament is configured.'],
                ]);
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

            $lockedTournament->load(['organizerUser', 'category', 'type', 'format', 'registration', 'swissSettings', 'city']);
            $lockedTournament->loadCount('players');

            return $lockedTournament;
        });
    }

    private function resolveHighestSwissRoundNumber(Tournament $tournament): int
    {
        return (int) TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
            ->max('round_number');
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
