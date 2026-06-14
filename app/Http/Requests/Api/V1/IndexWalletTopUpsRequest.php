<?php

namespace App\Http\Requests\Api\V1;

use App\Models\WalletTopUp;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexWalletTopUpsRequest extends FormRequest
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
                WalletTopUp::STATUS_PENDING,
                WalletTopUp::STATUS_PAID,
                WalletTopUp::STATUS_FAILED,
                WalletTopUp::STATUS_EXPIRED,
                WalletTopUp::STATUS_CANCELLED,
            ])],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
