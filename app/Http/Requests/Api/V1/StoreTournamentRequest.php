<?php

namespace App\Http\Requests\Api\V1;

use App\Models\TournamentFormat;
use App\Models\TournamentType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTournamentRequest extends FormRequest
{
    private const SWISS_RANKING_RULES = [
        'match_wins',
        'standings_points',
        'game_set_wins',
        'game_set_win_percentage',
        'game_set_difference',
        'wins_vs_tied_participants',
        'median_buchholz',
    ];

    private const ROUND_ROBIN_RANKING_RULES = [
        'match_wins',
        'standings_points',
        'game_set_wins',
        'game_set_win_percentage',
        'game_set_difference',
        'wins_vs_tied_participants',
        'points_scored',
        'game_wins',
        'points',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'category_id' => ['nullable', 'integer', 'exists:tournament_categories,id'],
            'type_id' => ['nullable', 'integer', 'exists:tournament_types,id', 'required_without:type_name'],
            'format_id' => ['nullable', 'integer', 'exists:tournament_formats,id', 'required_without:format_name'],
            'type_name' => ['nullable', Rule::in(['single_stage', 'double_stage']), 'required_without:type_id'],
            'format_name' => ['nullable', Rule::in([
                'single_elimination',
                'double_elimination',
                'swiss',
                'round_robin',
            ]), 'required_without:format_id'],
            'title' => ['required', 'string', 'max:255'],
            'slug' => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
                'regex:/^(?=.*[a-z])[a-z0-9]+(?:-[a-z0-9]+)*$/',
                'unique:tournaments,slug',
            ],
            'summary' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'banner_path' => ['nullable', 'string', 'max:255'],
            // PRD-26: a banner image is required to PUBLISH a tournament (data quality for discovery
            // + the PRD-08 banner surface). Drafts stay exempt so organizers can save incomplete
            // work; edits also stay optional (UpdateTournamentRequest).
            'banner' => ['required_unless:status,draft', 'file', 'image', 'max:5120'],
            'status' => [
                'nullable',
                Rule::in([
                    'draft',
                    'registration_open',
                    'registration_closed',
                    'ongoing',
                    'completed',
                    'cancelled',
                ]),
            ],
            'visibility' => ['sometimes', Rule::in(['public', 'private'])],
            'starts_at' => ['nullable', 'date', 'after_or_equal:today'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'max_players' => ['nullable', 'integer', 'min:1'],
            'has_placement_matches' => ['sometimes', 'boolean'],
            'placement_match_start' => ['nullable', 'integer', 'min:1'],
            'auto_assign_stations' => ['sometimes', 'boolean'],
            // PRD-26: region/province/city are required to PUBLISH (discovery + filtering); drafts exempt.
            'region_id' => ['required_unless:status,draft', 'integer', 'exists:regions,id'],
            'province_id' => ['required_unless:status,draft', 'integer', 'exists:provinces,id'],
            'city_id' => ['required_unless:status,draft', 'integer', 'exists:cities,id'],
            'swiss_points_match_win' => ['nullable', 'numeric', 'min:0'],
            'swiss_points_match_tie' => ['nullable', 'numeric', 'min:0'],
            'swiss_points_game_win' => ['nullable', 'numeric', 'min:0'],
            'swiss_points_game_tie' => ['nullable', 'numeric', 'min:0'],
            'swiss_points_bye' => ['nullable', 'numeric', 'min:0'],
            'swiss_ranking_mode' => ['nullable', 'string', Rule::in(self::SWISS_RANKING_RULES)],
            'swiss_tie_break_1' => ['nullable', 'string', Rule::in(self::SWISS_RANKING_RULES)],
            'swiss_tie_break_2' => ['nullable', 'string', Rule::in(self::SWISS_RANKING_RULES)],
            'swiss_tie_break_3' => ['nullable', 'string', Rule::in(self::SWISS_RANKING_RULES)],
            'round_robin_rounds_per_opponent' => ['nullable', 'integer', 'in:1,2,3'],
            'round_robin_points_match_win' => ['nullable', 'numeric', 'min:0'],
            'round_robin_points_match_tie' => ['nullable', 'numeric', 'min:0'],
            'round_robin_points_game_win' => ['nullable', 'numeric', 'min:0'],
            'round_robin_points_game_tie' => ['nullable', 'numeric', 'min:0'],
            'round_robin_points_bye' => ['nullable', 'numeric', 'min:0'],
            'round_robin_ranking_mode' => [
                'nullable',
                'string',
                Rule::in(self::ROUND_ROBIN_RANKING_RULES),
            ],
            'round_robin_tie_break_1' => ['nullable', 'string', Rule::in(self::ROUND_ROBIN_RANKING_RULES)],
            'round_robin_tie_break_2' => ['nullable', 'string', Rule::in(self::ROUND_ROBIN_RANKING_RULES)],
            'round_robin_tie_break_3' => ['nullable', 'string', Rule::in(self::ROUND_ROBIN_RANKING_RULES)],
            'double_elim_split_participants' => ['nullable', 'boolean'],
            'double_elim_grand_finals_mode' => [
                'nullable',
                'string',
                Rule::in(['reset', 'single', 'none']),
            ],
            'double_stage_group_size' => [
                Rule::requiredIf(fn (): bool => $this->isDoubleStage()),
                'nullable',
                'integer',
                'min:2',
                'max:32',
            ],
            'double_stage_advance_per_group' => [
                Rule::requiredIf(fn (): bool => $this->isDoubleStage()),
                'nullable',
                'integer',
                'min:1',
                'max:16',
            ],
            'double_stage_group_format_id' => [
                'nullable',
                'integer',
                'exists:tournament_formats,id',
                Rule::requiredIf(fn (): bool => $this->isDoubleStage() && ! $this->filled('double_stage_group_format_name')),
            ],
            'double_stage_group_format_name' => [
                'nullable',
                'string',
                Rule::in(['round_robin', 'swiss']),
                Rule::requiredIf(fn (): bool => $this->isDoubleStage() && ! $this->filled('double_stage_group_format_id')),
            ],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $formatName = $this->resolveFormatName();
            $groupFormatName = $this->resolveGroupFormatName();
            $isDoubleStage = $this->isDoubleStage();

            if ($isDoubleStage && ! in_array($formatName, ['single_elimination', 'double_elimination'], true)) {
                $validator->errors()->add(
                    'format_name',
                    'Double-stage tournaments require single or double elimination finals.'
                );
            }

            if ($isDoubleStage && ! in_array($groupFormatName, ['round_robin', 'swiss'], true)) {
                $validator->errors()->add(
                    'double_stage_group_format_name',
                    'Double-stage group format must be round robin or Swiss.'
                );
            }

            if ($isDoubleStage) {
                $groupSize = (int) $this->input('double_stage_group_size');
                $advancePerGroup = (int) $this->input('double_stage_advance_per_group');
                if ($groupSize > 0 && $advancePerGroup > $groupSize) {
                    $validator->errors()->add(
                        'double_stage_advance_per_group',
                        'Advance per group must be less than or equal to group size.'
                    );
                }
            }

        });
    }

    private function isDoubleStage(): bool
    {
        return $this->resolveTypeName() === 'double_stage';
    }

    private function resolveTypeName(): ?string
    {
        $typeName = $this->normalizeName($this->input('type_name'));
        if ($typeName !== null) {
            return $typeName;
        }

        $typeId = $this->input('type_id');
        if (! is_numeric($typeId)) {
            return null;
        }

        return $this->normalizeName(
            TournamentType::query()->whereKey((int) $typeId)->value('name')
        );
    }

    private function resolveFormatName(): ?string
    {
        $formatName = $this->normalizeName($this->input('format_name'));
        if ($formatName !== null) {
            return $formatName;
        }

        $formatId = $this->input('format_id');
        if (! is_numeric($formatId)) {
            return null;
        }

        return $this->normalizeName(
            TournamentFormat::query()->whereKey((int) $formatId)->value('name')
        );
    }

    private function resolveGroupFormatName(): ?string
    {
        $groupFormatName = $this->normalizeName($this->input('double_stage_group_format_name'));
        if ($groupFormatName !== null) {
            return $groupFormatName;
        }

        $groupFormatId = $this->input('double_stage_group_format_id');
        if (! is_numeric($groupFormatId)) {
            return null;
        }

        return $this->normalizeName(
            TournamentFormat::query()->whereKey((int) $groupFormatId)->value('name')
        );
    }

    private function normalizeName(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));
        $normalized = str_replace([' ', '-'], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized);

        if (! is_string($normalized) || $normalized === '') {
            return null;
        }

        return $normalized;
    }
}
