<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResolveIncidentReportRequest extends FormRequest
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
            'decision' => ['required', Rule::in(['resolved', 'rejected'])],
            'decision_note' => ['required', 'string', 'min:3', 'max:1000'],
            'severity' => ['sometimes', Rule::in(['low', 'medium', 'high', 'critical'])],
            'penalty_points' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'penalty_target' => ['sometimes', Rule::in(['reporter', 'reported_player'])],
            'reporter_penalty_points' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
        ];
    }
}
