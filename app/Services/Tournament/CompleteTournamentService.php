<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentRound;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompleteTournamentService
{
    public function handle(Tournament $tournament): Tournament
    {
        return DB::transaction(function () use ($tournament): Tournament {
            $locked = Tournament::query()
                ->whereKey($tournament->id)
                ->with(['format', 'type', 'swissSettings', 'doubleStageSettings.groupStageFormat'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'ongoing') {
                throw ValidationException::withMessages([
                    'status' => ['Only ongoing tournaments can be ended.'],
                ]);
            }

            $formatKey = $this->normalizeFormatKey($locked->format?->name);
            $typeKey = $this->normalizeFormatKey($locked->type?->name);
            $isDoubleStage = $typeKey === 'double_stage';

            if (! $isDoubleStage && $formatKey === 'swiss' && $locked->swissSettings?->total_rounds !== null) {
                $configuredRounds = (int) $locked->swissSettings->total_rounds;
                $generatedSwissRounds = (int) TournamentRound::query()
                    ->where('tournament_id', $locked->id)
                    ->whereNull('group_number')
                    ->whereRaw("LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) = ?", ['swiss'])
                    ->count();

                if ($generatedSwissRounds < $configuredRounds) {
                    throw ValidationException::withMessages([
                        'rounds' => ["All {$configuredRounds} configured Swiss rounds must be played before ending the tournament."],
                    ]);
                }
            }

            if ($isDoubleStage && ! $this->hasGeneratedFinalsBracket($locked)) {
                throw ValidationException::withMessages([
                    'finals' => ['Double-stage finals must be generated and completed before ending the tournament.'],
                ]);
            }

            $incompleteCount = (int) TournamentMatch::query()
                ->where('tournament_id', $locked->id)
                ->where('is_bye', false)
                ->whereNotNull('participant1_id')
                ->whereNotNull('participant2_id')
                ->where('status', '!=', 'completed')
                ->count();

            if ($incompleteCount > 0) {
                throw ValidationException::withMessages([
                    'matches' => ["{$incompleteCount} playable match(es) still have pending results. All playable matches must be completed before ending the tournament."],
                ]);
            }

            $locked->update(['status' => 'completed']);
            $locked->load([
                'organizerUser',
                'category',
                'type',
                'format',
                'registration',
                'swissSettings',
                'doubleStageSettings.groupStageFormat',
                'city',
            ]);
            $locked->loadCount('players');

            return $locked;
        });
    }

    private function hasGeneratedFinalsBracket(Tournament $tournament): bool
    {
        return TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('group_number')
            ->whereRaw(
                "LOWER(REPLACE(COALESCE(bracket_type, ''), '-', '_')) in (?, ?)",
                ['single_elimination', 'double_elimination']
            )
            ->exists();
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
