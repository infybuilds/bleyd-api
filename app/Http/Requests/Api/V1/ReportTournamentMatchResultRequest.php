<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReportTournamentMatchResultRequest extends FormRequest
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
            'status' => ['sometimes', Rule::in(['completed'])],
            'result' => ['required', Rule::in(['p1', 'p2', 'draw', 'bye'])],
            'winner_player_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_players,id'],
            'participant1_score' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'participant2_score' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }
}
