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
            'gcash_account_name' => ['required', 'string', 'min:2', 'max:120'],
            'gcash_mobile_number' => ['required', 'string', 'regex:/^(09|\+639)[0-9]{9}$/'],
            'user_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
