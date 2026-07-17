<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreWalletWithdrawalRequest extends FormRequest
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
            'amount_bz' => ['required', 'numeric', 'min:1'],
            'bank_name' => ['required', 'string', 'min:2', 'max:120'],
            'account_name' => ['required', 'string', 'min:2', 'max:120'],
            'account_number' => ['required', 'string', 'min:5', 'max:34'],
            'user_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'bank_name.required' => 'Enter the exact online bank or e-wallet name (e.g. GCash, Maya, BPI, a rural or network bank).',
        ];
    }
}
