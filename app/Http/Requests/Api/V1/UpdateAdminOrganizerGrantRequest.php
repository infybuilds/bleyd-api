<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAdminOrganizerGrantRequest extends FormRequest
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
            'valid_until' => ['sometimes', 'nullable', 'date'],
            'free_tournament_creations_remaining' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ];
    }
}
