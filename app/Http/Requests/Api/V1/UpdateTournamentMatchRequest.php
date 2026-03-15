<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTournamentMatchRequest extends FormRequest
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
            'round_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_rounds,id'],
            'station_id' => ['sometimes', 'nullable', 'integer', Rule::exists('tournament_stations', 'id')->where('tournament_id', $this->route('tournament')->id)],
            'participant1_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_players,id'],
            'participant2_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_players,id'],
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', Rule::in(['pending', 'ongoing'])],
            'is_bye' => ['sometimes', 'boolean'],
        ];
    }
}
