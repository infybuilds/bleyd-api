<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTournamentPlayerRequest extends FormRequest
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
            'user_id' => ['sometimes', 'integer', 'exists:player_profiles,id'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_categories,id'],
            'payment_proof_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'payment_proof_file' => ['sometimes', 'nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:4096'],
            'status' => [
                'sometimes',
                Rule::in(['pending', 'active', 'disqualified', 'cancelled', 'denied', 'inactive']),
            ],
            'check_in' => ['sometimes', 'boolean'],
        ];
    }
}
