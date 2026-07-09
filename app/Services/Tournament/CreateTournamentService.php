<?php

namespace App\Services\Tournament;

use App\Models\OrganizerGrant;
use App\Models\Tournament;
use App\Models\TournamentDoubleElimSetting;
use App\Models\TournamentDoubleStageSetting;
use App\Models\TournamentFormat;
use App\Models\TournamentRoundRobinSetting;
use App\Models\TournamentSwissSetting;
use App\Models\TournamentType;
use App\Models\User;
use App\Services\Wallet\WalletService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateTournamentService
{
    private const TOURNAMENT_CREATION_FEE_MINOR = 2500;

    private const DEFAULT_SWISS_RANKING_MODE = 'standings_points';

    private const DEFAULT_SWISS_TIE_BREAKS = [
        'game_set_wins',
        'game_set_difference',
        'median_buchholz',
    ];

    private const DEFAULT_ROUND_ROBIN_RANKING_MODE = 'match_wins';

    private const DEFAULT_ROUND_ROBIN_TIE_BREAKS = [
        'wins_vs_tied_participants',
        'game_set_wins',
        'standings_points',
    ];

    private const FORMAT_SETTING_PAYLOAD_KEYS = [
        'swiss_points_match_win',
        'swiss_points_match_tie',
        'swiss_points_game_win',
        'swiss_points_game_tie',
        'swiss_points_bye',
        'swiss_ranking_mode',
        'swiss_tie_break_1',
        'swiss_tie_break_2',
        'swiss_tie_break_3',
        'round_robin_rounds_per_opponent',
        'round_robin_points_match_win',
        'round_robin_points_match_tie',
        'round_robin_points_game_win',
        'round_robin_points_game_tie',
        'round_robin_points_bye',
        'round_robin_ranking_mode',
        'round_robin_tie_break_1',
        'round_robin_tie_break_2',
        'round_robin_tie_break_3',
        'double_elim_split_participants',
        'double_elim_grand_finals_mode',
        'double_stage_group_size',
        'double_stage_advance_per_group',
        'double_stage_group_format_id',
        'double_stage_group_format_name',
    ];

    public function __construct(
        private readonly WalletService $walletService,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(array $payload, ?UploadedFile $bannerUpload, User $user): Tournament
    {
        $payload = $this->resolveTypeAndFormatIds($payload);
        $settingPayload = Arr::only($payload, self::FORMAT_SETTING_PAYLOAD_KEYS);
        $payload = Arr::except($payload, self::FORMAT_SETTING_PAYLOAD_KEYS);
        $payload['organizer_user_id'] = (int) $user->id;

        /** @var Tournament $tournament */
        $tournament = DB::transaction(function () use ($payload, $settingPayload, $bannerUpload, $user): Tournament {
            $created = Tournament::query()->create($payload);
            $this->persistFormatSettings($created, $settingPayload);

            if ($bannerUpload instanceof UploadedFile) {
                $created->banner_path = $bannerUpload->store("tournament-banners/{$created->id}", 'public');
                $created->save();
            }

            $this->applyOrganizerTournamentCreationPolicy($user, $created->id);

            return $created;
        });

        return $tournament;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function resolveTypeAndFormatIds(array $payload): array
    {
        $typeName = $this->normalizeDictionaryName($payload['type_name'] ?? null);
        $formatName = $this->normalizeDictionaryName($payload['format_name'] ?? null);
        $groupFormatName = $this->normalizeDictionaryName($payload['double_stage_group_format_name'] ?? null);

        unset($payload['type_name'], $payload['format_name'], $payload['double_stage_group_format_name']);

        if (! isset($payload['type_id']) && $typeName !== null) {
            $type = TournamentType::query()->firstOrCreate(['name' => $typeName]);
            $payload['type_id'] = (int) $type->id;
        }

        if (! isset($payload['format_id']) && $formatName !== null) {
            $format = TournamentFormat::query()->firstOrCreate(['name' => $formatName]);
            $payload['format_id'] = (int) $format->id;
        }

        if (! isset($payload['double_stage_group_format_id']) && $groupFormatName !== null) {
            $groupStageFormat = TournamentFormat::query()->firstOrCreate(['name' => $groupFormatName]);
            $payload['double_stage_group_format_id'] = (int) $groupStageFormat->id;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $settingPayload
     */
    private function persistFormatSettings(Tournament $tournament, array $settingPayload): void
    {
        $tournament->loadMissing(['format', 'type']);

        $formatName = $this->normalizeDictionaryName($tournament->format?->name);
        $typeName = $this->normalizeDictionaryName($tournament->type?->name);
        $groupStageFormatId = isset($settingPayload['double_stage_group_format_id'])
            ? (int) $settingPayload['double_stage_group_format_id']
            : null;
        $groupStageFormatName = null;

        if ($groupStageFormatId !== null && $groupStageFormatId > 0) {
            $groupStageFormatName = $this->normalizeDictionaryName(
                TournamentFormat::query()->whereKey($groupStageFormatId)->value('name')
            );
        }

        $isDoubleStage = $typeName === 'double_stage';
        $requiresSwissSettings = $formatName === 'swiss' || ($isDoubleStage && $groupStageFormatName === 'swiss');
        $requiresRoundRobinSettings = $formatName === 'round_robin'
            || ($isDoubleStage && $groupStageFormatName === 'round_robin');

        if ($requiresSwissSettings) {
            $swissRankingMode = $this->normalizeSwissRankingMode(
                $settingPayload['swiss_ranking_mode'] ?? null
            );
            $swissTieBreaks = $this->resolveTieBreakChain(
                [
                    $settingPayload['swiss_tie_break_1'] ?? null,
                    $settingPayload['swiss_tie_break_2'] ?? null,
                    $settingPayload['swiss_tie_break_3'] ?? null,
                ],
                self::DEFAULT_SWISS_TIE_BREAKS,
                fn (?string $value): ?string => $this->normalizeSwissTieBreakRule($value)
            );

            TournamentSwissSetting::query()->updateOrCreate(
                ['tournament_id' => (int) $tournament->id],
                [
                    'points_match_win' => $settingPayload['swiss_points_match_win'] ?? 1.0,
                    'points_match_tie' => $settingPayload['swiss_points_match_tie'] ?? 0.5,
                    'points_game_win' => $settingPayload['swiss_points_game_win'] ?? 0.0,
                    'points_game_tie' => $settingPayload['swiss_points_game_tie'] ?? 0.0,
                    'points_bye' => $settingPayload['swiss_points_bye'] ?? 1.0,
                    'ranking_mode' => $swissRankingMode,
                    'tie_break_1' => $swissTieBreaks[0],
                    'tie_break_2' => $swissTieBreaks[1],
                    'tie_break_3' => $swissTieBreaks[2],
                ]
            );
        }

        if ($requiresRoundRobinSettings) {
            $roundRobinRankingMode = $this->normalizeRoundRobinRankingMode(
                $settingPayload['round_robin_ranking_mode'] ?? null
            );
            $roundRobinTieBreaks = $this->resolveTieBreakChain(
                [
                    $settingPayload['round_robin_tie_break_1'] ?? null,
                    $settingPayload['round_robin_tie_break_2'] ?? null,
                    $settingPayload['round_robin_tie_break_3'] ?? null,
                ],
                self::DEFAULT_ROUND_ROBIN_TIE_BREAKS,
                fn (?string $value): ?string => $this->normalizeRoundRobinTieBreakRule($value)
            );

            TournamentRoundRobinSetting::query()->updateOrCreate(
                ['tournament_id' => (int) $tournament->id],
                [
                    'rounds_per_opponent' => (int) ($settingPayload['round_robin_rounds_per_opponent'] ?? 1),
                    'ranking_mode' => $roundRobinRankingMode,
                    'points_match_win' => $settingPayload['round_robin_points_match_win'] ?? 1.0,
                    'points_match_tie' => $settingPayload['round_robin_points_match_tie'] ?? 0.5,
                    'points_game_win' => $settingPayload['round_robin_points_game_win'] ?? 0.0,
                    'points_game_tie' => $settingPayload['round_robin_points_game_tie'] ?? 0.0,
                    'points_bye' => $settingPayload['round_robin_points_bye'] ?? 1.0,
                    'tie_break_1' => $roundRobinTieBreaks[0],
                    'tie_break_2' => $roundRobinTieBreaks[1],
                    'tie_break_3' => $roundRobinTieBreaks[2],
                ]
            );
        }

        if ($formatName === 'double_elimination') {
            TournamentDoubleElimSetting::query()->updateOrCreate(
                ['tournament_id' => (int) $tournament->id],
                [
                    'split_participants' => (bool) ($settingPayload['double_elim_split_participants'] ?? false),
                    'grand_finals_mode' => $settingPayload['double_elim_grand_finals_mode'] ?? 'reset',
                ]
            );
        }

        if ($isDoubleStage) {
            TournamentDoubleStageSetting::query()->updateOrCreate(
                ['tournament_id' => (int) $tournament->id],
                [
                    'group_size' => (int) ($settingPayload['double_stage_group_size'] ?? 4),
                    'advance_per_group' => (int) ($settingPayload['double_stage_advance_per_group'] ?? 2),
                    'group_stage_format_id' => $groupStageFormatId,
                ]
            );
        }
    }

    private function applyOrganizerTournamentCreationPolicy(User $user, int $tournamentId): void
    {
        /** @var OrganizerGrant|null $grant */
        $grant = OrganizerGrant::query()
            ->where('user_id', (int) $user->id)
            ->lockForUpdate()
            ->first();

        if (! $grant) {
            throw ValidationException::withMessages([
                'organizer' => ['Organizer status is inactive or expired. Please re-apply as organizer.'],
            ]);
        }

        if (
            $grant->status !== 'active'
            || ! $grant->valid_until
            || $grant->valid_until->lt(now()->startOfDay())
        ) {
            throw ValidationException::withMessages([
                'organizer' => ['Organizer status is inactive or expired. Please re-apply as organizer.'],
            ]);
        }

        if ((int) $grant->free_tournament_creations_remaining > 0) {
            $grant->free_tournament_creations_remaining = max(
                0,
                (int) $grant->free_tournament_creations_remaining - 1
            );

            // PRD-02: log the free-credit creation so it is auditable in the admin ledger.
            $this->walletService->recordFreeTournamentCreation(
                $user,
                Tournament::class,
                $tournamentId,
            );
        } else {
            $this->walletService->chargeTournamentCreationFee(
                $user,
                self::TOURNAMENT_CREATION_FEE_MINOR,
                Tournament::class,
                $tournamentId,
                'Tournament creation fee.'
            );
        }

        // Persist only the free-creation decrement. Grant validity is set at approval/
        // renewal (TournamentRequestController::review), not silently extended on every
        // creation — otherwise expiry (PRD-05) could never fire for an active creator.
        $grant->save();
    }

    private function normalizeDictionaryName(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized);

        if (! is_string($normalized) || $normalized === '') {
            return null;
        }

        return $normalized;
    }

    private function normalizeSwissRankingMode(mixed $value): string
    {
        return $this->normalizeSwissTieBreakRule($value) ?? self::DEFAULT_SWISS_RANKING_MODE;
    }

    private function normalizeSwissTieBreakRule(mixed $value): ?string
    {
        $normalized = $this->normalizeDictionaryName($value);
        $allowed = [
            'match_wins',
            'standings_points',
            'game_set_wins',
            'game_set_win_percentage',
            'game_set_difference',
            'wins_vs_tied_participants',
            'median_buchholz',
        ];

        return in_array($normalized, $allowed, true) ? $normalized : null;
    }

    private function normalizeRoundRobinRankingMode(mixed $value): string
    {
        return $this->normalizeRoundRobinTieBreakRule($value) ?? self::DEFAULT_ROUND_ROBIN_RANKING_MODE;
    }

    private function normalizeRoundRobinTieBreakRule(mixed $value): ?string
    {
        $normalized = $this->normalizeDictionaryName($value);

        return match ($normalized) {
            'points_scored', 'game_wins' => 'game_set_wins',
            'points' => 'standings_points',
            'match_wins',
            'standings_points',
            'game_set_wins',
            'game_set_win_percentage',
            'game_set_difference',
            'wins_vs_tied_participants' => $normalized,
            default => null,
        };
    }

    /**
     * @param  array<int, mixed>  $submittedValues
     * @param  array<int, string>  $defaults
     * @param  callable(?string): ?string  $normalizer
     * @return array<int, string>
     */
    private function resolveTieBreakChain(array $submittedValues, array $defaults, callable $normalizer): array
    {
        $resolved = [];

        foreach ($submittedValues as $value) {
            $normalized = $normalizer(is_string($value) ? $value : null);
            if ($normalized === null || in_array($normalized, $resolved, true)) {
                continue;
            }

            $resolved[] = $normalized;
        }

        foreach ($defaults as $value) {
            if (in_array($value, $resolved, true)) {
                continue;
            }

            $resolved[] = $value;
        }

        return array_slice($resolved, 0, 3);
    }
}
