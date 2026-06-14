<?php

namespace App\Http\Requests\Api\V1;

use App\Models\WalletWithdrawalRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexWalletWithdrawalsRequest extends FormRequest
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
            'status' => ['sometimes', Rule::in([
                WalletWithdrawalRequest::STATUS_PENDING,
                WalletWithdrawalRequest::STATUS_APPROVED,
                WalletWithdrawalRequest::STATUS_REJECTED,
                WalletWithdrawalRequest::STATUS_CANCELLED,
            ])],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
