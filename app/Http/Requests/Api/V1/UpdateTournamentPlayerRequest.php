<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTournamentPlayerRequest extends FormRequest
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
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_categories,id'],
            'group_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_groups,id'],
            'seed' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'status' => [
                'sometimes',
                Rule::in(['pending', 'active', 'disqualified', 'cancelled', 'denied', 'inactive']),
            ],
            'wins' => ['sometimes', 'integer', 'min:0'],
            'losses' => ['sometimes', 'integer', 'min:0'],
            'draws' => ['sometimes', 'integer', 'min:0'],
            'group_number' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'final_rank' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'eliminated' => ['sometimes', 'boolean'],
            'bracket' => ['sometimes', Rule::in(['upper', 'lower'])],
            'score' => ['sometimes', 'nullable', 'numeric'],
            'payment_proof_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'check_in' => ['sometimes', 'boolean'],
            'checked_in_at' => ['sometimes', 'nullable', 'date'],
            'checked_in_by' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
        ];
    }
}
