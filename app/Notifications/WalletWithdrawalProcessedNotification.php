<?php

namespace App\Notifications;

use App\Models\WalletWithdrawalRequest;
use App\Services\Wallet\WalletMoney;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WalletWithdrawalProcessedNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly WalletWithdrawalRequest $withdrawal
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'wallet_withdrawal_'.$this->withdrawal->status,
            'withdrawal_id' => $this->withdrawal->id,
            'status' => $this->withdrawal->status,
            'amount_bz' => WalletMoney::minorToDecimal((int) $this->withdrawal->amount_bz_minor),
            'fee_bz' => WalletMoney::minorToDecimal((int) $this->withdrawal->fee_bz_minor),
            'net_bz' => WalletMoney::minorToDecimal((int) $this->withdrawal->net_bz_minor),
            'payout_sender_name' => $this->withdrawal->payout_sender_name,
            'payout_sender_mobile' => $this->withdrawal->payout_sender_mobile,
            'payout_reference' => $this->withdrawal->payout_reference,
            'rejection_reason' => $this->withdrawal->rejection_reason,
            'processed_at' => $this->withdrawal->processed_at?->toISOString(),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if ($this->withdrawal->status === WalletWithdrawalRequest::STATUS_REJECTED) {
            return (new MailMessage)
                ->subject('Bleyd withdrawal rejected')
                ->line('Your BLEYDZ withdrawal request was rejected.')
                ->line('Amount: '.$this->formatBz($this->withdrawal->amount_bz_minor))
                ->line('Reason: '.$this->withdrawal->rejection_reason);
        }

        $message = (new MailMessage)
            ->subject('Bleyd withdrawal approved')
            ->line('Your BLEYDZ withdrawal request was approved and processed.')
            ->line('Amount: '.$this->formatBz($this->withdrawal->amount_bz_minor))
            ->line('Fee: '.$this->formatBz($this->withdrawal->fee_bz_minor))
            ->line('Net payout: '.$this->formatBz($this->withdrawal->net_bz_minor));

        // PRD-39: sender name is now optional — only surface it when recorded.
        if ($this->withdrawal->payout_sender_name) {
            $message->line('Sent by: '.$this->withdrawal->payout_sender_name);
        }

        if ($this->withdrawal->payout_reference) {
            $message->line('Reference: '.$this->withdrawal->payout_reference);
        }

        return $message;
    }

    private function formatBz(int $amountMinor): string
    {
        return WalletMoney::minorToDecimal($amountMinor).' BZ';
    }
}
