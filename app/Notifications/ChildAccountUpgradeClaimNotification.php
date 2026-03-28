<?php

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ChildAccountUpgradeClaimNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $bladerName,
        private readonly string $token,
        private readonly CarbonInterface $expiresAt,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $frontendBaseUrl = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $claimUrl = "{$frontendBaseUrl}/child-account-upgrade?token=".rawurlencode($this->token);

        return (new MailMessage)
            ->subject('Complete your Bleyd account upgrade')
            ->greeting('Bleyd account upgrade')
            ->line("An account upgrade was started for {$this->bladerName}.")
            ->line('Use this secure link to set a password and finish creating the new independent Bleyd account.')
            ->action('Complete Account Upgrade', $claimUrl)
            ->line('Player stats and history will stay attached to this blader identity.')
            ->line('This link expires on '.$this->expiresAt->setTimezone(config('app.timezone', 'UTC'))->format('M j, Y g:i A').'.')
            ->line('If you were not expecting this request, you can safely ignore this email.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [];
    }
}
