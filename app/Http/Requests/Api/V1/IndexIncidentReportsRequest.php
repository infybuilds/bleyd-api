<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexIncidentReportsRequest extends FormRequest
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
            'status' => ['sometimes', Rule::in(['open', 'under_review', 'resolved', 'rejected', 'closed'])],
            'severity' => ['sometimes', Rule::in(['low', 'medium', 'high', 'critical'])],
            'source_type' => ['sometimes', Rule::in(['battle', 'tournament_match', 'tournament', 'profile', 'other'])],
            'source_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'reporter_user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'reported_user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
