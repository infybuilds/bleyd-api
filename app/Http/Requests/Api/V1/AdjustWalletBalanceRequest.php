<?php

namespace App\Http\Requests\Api\V1;

use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Http\FormRequest;

class AdjustWalletBalanceRequest extends FormRequest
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
            'direction' => ['required', 'string', 'in:'.WalletService::ADJUSTMENT_CREDIT.','.WalletService::ADJUSTMENT_DEBIT],
            'amount_bz' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}
