<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Wallet\WalletMoney;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Route;

class WalletWithdrawalRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'wallet_id' => $this->wallet_id,
            'amount_bz' => WalletMoney::minorToDecimal((int) $this->amount_bz_minor),
            'fee_rate_percent' => (string) $this->fee_rate_percent,
            'fee_bz' => WalletMoney::minorToDecimal((int) $this->fee_bz_minor),
            'net_bz' => WalletMoney::minorToDecimal((int) $this->net_bz_minor),
            'bank_name' => $this->bank_name,
            'account_name' => $this->account_name,
            'account_number' => $this->account_number,
            'user_notes' => $this->user_notes,
            'admin_notes' => $this->admin_notes,
            'status' => $this->status,
            'processing_due_at' => $this->processing_due_at,
            'processed_at' => $this->processed_at,
            'is_overdue' => $this->status === 'pending' && $this->processing_due_at
                ? $this->processing_due_at->isPast()
                : false,
            'payout_sender_name' => $this->payout_sender_name,
            'payout_sender_mobile' => $this->payout_sender_mobile,
            'payout_reference' => $this->payout_reference,
            'payout_receipt_url' => $this->payout_receipt_path && Route::has('wallet.withdrawals.receipt')
                ? route('wallet.withdrawals.receipt', ['withdrawal' => $this->id])
                : null,
            'rejection_reason' => $this->rejection_reason,
            'reviewed_by_user_id' => $this->reviewed_by_user_id,
            'reviewed_at' => $this->reviewed_at,
            'user' => $this->whenLoaded('user', function (): ?array {
                if (! $this->user) {
                    return null;
                }

                return [
                    'id' => $this->user->id,
                    'blader_name' => $this->user->blader_name,
                    'email' => $this->user->email,
                ];
            }),
            'reviewed_by_user' => $this->whenLoaded('reviewedByUser', function (): ?array {
                if (! $this->reviewedByUser) {
                    return null;
                }

                return [
                    'id' => $this->reviewedByUser->id,
                    'blader_name' => $this->reviewedByUser->blader_name,
                    'email' => $this->reviewedByUser->email,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
