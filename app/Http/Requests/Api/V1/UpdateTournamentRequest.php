<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Tournament;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTournamentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $tournament = $this->route('tournament');
        $enforceFutureOrTodayStartDate = ! (
            $tournament instanceof Tournament
            && in_array(
                strtolower((string) $tournament->status),
                ['ongoing', 'completed', 'cancelled'],
                true
            )
        );

        return [
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_categories,id'],
            'type_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_types,id'],
            'format_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_formats,id'],
            'type_name' => ['sometimes', 'nullable', Rule::in(['single_stage', 'double_stage'])],
            'format_name' => ['sometimes', 'nullable', Rule::in([
                'single_elimination',
                'double_elimination',
                'swiss',
                'round_robin',
            ])],
            'winner_player_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_players,id'],
            'title' => ['sometimes', 'string', 'max:255'],
            'slug' => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
                'regex:/^(?=.*[a-z])[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('tournaments', 'slug')
                    ->ignore((int) ($this->route('tournament')?->id ?? 0)),
            ],
            'summary' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'banner_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'banner' => ['sometimes', 'file', 'image', 'max:5120'],
            'remove_banner' => ['sometimes', 'boolean'],
            'status' => [
                'sometimes',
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
            'starts_at' => [
                'sometimes',
                'nullable',
                'date',
                Rule::when($enforceFutureOrTodayStartDate, ['after_or_equal:today']),
            ],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
            'max_players' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'has_placement_matches' => ['sometimes', 'boolean'],
            'placement_match_start' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'auto_assign_stations' => ['sometimes', 'boolean'],
            'region_id' => ['sometimes', 'nullable', 'integer', 'exists:regions,id'],
            'province_id' => ['sometimes', 'nullable', 'integer', 'exists:provinces,id'],
            'city_id' => ['sometimes', 'nullable', 'integer', 'exists:cities,id'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $tournament = $this->route('tournament');

            if (! $tournament instanceof Tournament) {
                return;
            }

            foreach (['type_id', 'type_name', 'format_id', 'format_name'] as $field) {
                if (! $this->exists($field)) {
                    continue;
                }

                $validator->errors()->add(
                    $field,
                    'Tournament format can only be set during creation.'
                );
            }
        });
    }
}
