<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class ApproveWalletWithdrawalRequest extends FormRequest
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
            'payout_sender_name' => ['required', 'string', 'min:2', 'max:120'],
            'payout_sender_mobile' => ['required', 'string', 'regex:/^\+639[0-9]{9}$/'],
            'payout_reference' => ['nullable', 'string', 'max:120'],
            'payout_receipt' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'admin_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
