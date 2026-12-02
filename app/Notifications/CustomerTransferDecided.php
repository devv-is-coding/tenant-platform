<?php

namespace App\Notifications;

use App\Enums\CustomerTransferStatus;
use App\Models\CustomerTransfer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a customer by email how the agency they asked to leave decided. By
 * email, because a released customer's tokens are all revoked, so the app
 * cannot tell them. Sent once the decision is committed.
 */
class CustomerTransferDecided extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public CustomerTransfer $transfer)
    {
        $this->afterCommit();
    }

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
        $agencies = [
            'from' => $this->transfer->fromTenant?->name,
            'to' => $this->transfer->toTenant?->name,
        ];

        if ($this->transfer->status === CustomerTransferStatus::Released) {
            return (new MailMessage)
                ->subject(__('You can now use :to\'s app', $agencies))
                ->line(__(':from released your account, so it now belongs to :to.', $agencies))
                ->line(__('Sign in to :to\'s app with the same email and password. You were signed out of :from\'s app.', $agencies))
                ->line(__('Your bookings with :from stay with :from.', $agencies));
        }

        return (new MailMessage)
            ->subject(__('Your request to move to :to was declined', $agencies))
            ->line(__(':from declined your request to move your account to :to.', $agencies))
            ->line(__('Their reason: :reason', ['reason' => $this->transfer->decline_reason]))
            ->line(__('Your account still belongs to :from, and you can keep using its app.', $agencies));
    }
}
