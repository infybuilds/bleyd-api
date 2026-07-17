<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexRankingBoardScoresRequest extends FormRequest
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
            'sort_by' => ['sometimes', Rule::in(['rank_position', 'points', 'last_activity_at'])],
            'sort_dir' => ['sometimes', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'include_unranked' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'region_id' => ['sometimes', 'integer', 'min:1'],
            'province_id' => ['sometimes', 'integer', 'min:1'],
            'city_id' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
