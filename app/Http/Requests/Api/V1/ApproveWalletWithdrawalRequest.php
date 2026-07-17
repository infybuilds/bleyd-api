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
        // PRD-39: sender name/mobile are now optional (kept for records but no longer required);
        // the GCash reference is the required identifier. Receipt image stays required.
        return [
            'payout_sender_name' => ['nullable', 'string', 'min:2', 'max:120'],
            'payout_sender_mobile' => ['nullable', 'string', 'regex:/^\+639[0-9]{9}$/'],
            'payout_reference' => ['required', 'string', 'max:120'],
            'payout_receipt' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'admin_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
