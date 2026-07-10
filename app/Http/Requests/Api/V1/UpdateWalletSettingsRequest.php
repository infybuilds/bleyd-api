<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class UpdateWalletSettingsRequest extends FormRequest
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
            'withdrawal_fee_rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'minimum_top_up_php' => ['required', 'numeric', 'min:0.01', 'max:99999999.99'],
            'tournament_creation_fee_bz' => ['sometimes', 'numeric', 'min:0', 'max:99999999.99'],
            'minimum_withdrawal_bz' => ['sometimes', 'numeric', 'min:0.01', 'max:99999999.99'],
        ];
    }
}
