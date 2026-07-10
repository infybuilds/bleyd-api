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
            'require_approval' => ['sometimes', 'boolean'],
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

            $feeType = $this->input('fee_type');
            $feeAmount = $this->input('fee_amount');
            $requirePayment = $this->boolean('require_payment');

            if ($feeType === 'paid') {
                if (! $this->exists('fee_amount') || ! is_numeric($feeAmount) || (float) $feeAmount <= 0) {
                    $validator->errors()->add(
                        'fee_amount',
                        'Paid tournaments must have a registration fee greater than zero.'
                    );
                }

                if (! $requirePayment) {
                    $validator->errors()->add(
                        'require_payment',
                        'Paid tournaments must require payment.'
                    );
                }
            }

            if ($this->exists('fee_amount') && $feeType !== 'paid') {
                $validator->errors()->add(
                    'fee_amount',
                    'Only paid tournaments may define a registration fee.'
                );
            }

            if ($requirePayment && $feeType !== 'paid') {
                $validator->errors()->add(
                    'require_payment',
                    'Only paid tournaments can require payment.'
                );
            }
        });
    }
}
