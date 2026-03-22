<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Tournament;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertTournamentRegistrationRequest extends FormRequest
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
            'registration_type' => ['sometimes', Rule::in(['manual', 'open_signup'])],
            'fee_type' => ['sometimes', Rule::in(['free', 'paid'])],
            'fee_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'require_payment' => ['sometimes', 'boolean'],
            'require_check_in' => ['sometimes', 'boolean'],
            'check_in_duration' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'check_in_admin_only' => ['sometimes', 'boolean'],
            'check_in_closed_at' => ['sometimes', 'nullable', 'date'],
            'is_tentative' => ['sometimes', 'boolean'],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:100'],
            'registration_start_at' => ['sometimes', 'nullable', 'date'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $tournament = $this->route('tournament');

            if (! $tournament instanceof Tournament) {
                return;
            }

            if (! $tournament->registration()->exists()) {
                return;
            }

            foreach (['fee_type', 'fee_amount', 'require_payment'] as $field) {
                if (! $this->exists($field)) {
                    continue;
                }

                $validator->errors()->add(
                    $field,
                    'Registration fee can only be set during creation.'
                );
            }
        });
    }
}
