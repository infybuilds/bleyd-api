<?php

namespace App\Http\Requests\Api\V1;

use App\Models\WalletWithdrawalRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewWalletWithdrawalRequest extends FormRequest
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
            'status' => ['required', Rule::in([
                WalletWithdrawalRequest::STATUS_APPROVED,
                WalletWithdrawalRequest::STATUS_REJECTED,
            ])],
            'admin_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
