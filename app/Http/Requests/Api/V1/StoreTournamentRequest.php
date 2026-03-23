<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTournamentRequest extends FormRequest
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
        return [
            'category_id' => ['nullable', 'integer', 'exists:tournament_categories,id'],
            'type_id' => ['nullable', 'integer', 'exists:tournament_types,id'],
            'format_id' => ['nullable', 'integer', 'exists:tournament_formats,id'],
            'type_name' => ['sometimes', 'nullable', Rule::in(['single_stage', 'double_stage'])],
            'format_name' => ['sometimes', 'nullable', Rule::in([
                'single_elimination',
                'double_elimination',
                'swiss',
                'round_robin',
            ])],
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
            'banner' => ['sometimes', 'file', 'image', 'max:5120'],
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
            'starts_at' => ['nullable', 'date', 'after_or_equal:today'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'max_players' => ['nullable', 'integer', 'min:1'],
            'has_placement_matches' => ['sometimes', 'boolean'],
            'placement_match_start' => ['nullable', 'integer', 'min:1'],
            'auto_assign_stations' => ['sometimes', 'boolean'],
            'region_id' => ['nullable', 'integer', 'exists:regions,id'],
            'province_id' => ['nullable', 'integer', 'exists:provinces,id'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
        ];
    }
}
