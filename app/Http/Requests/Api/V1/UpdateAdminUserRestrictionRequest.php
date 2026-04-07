<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAdminUserRestrictionRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_DURATIONS = [
        '1_day',
        '1_week',
        '1_month',
        '3_months',
        'permanent',
    ];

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
            'duration' => ['required', Rule::in(self::ALLOWED_DURATIONS)],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
