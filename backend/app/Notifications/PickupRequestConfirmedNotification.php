<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsEcoCycleMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Template for the pickup module: sent to a resident when their pickup request
 * is received. Takes plain values so it does not depend on pickup models yet.
 */
class PickupRequestConfirmedNotification extends Notification
{
    use BuildsEcoCycleMail, Queueable;

    /** @param list<string> $categories */
    public function __construct(
        public readonly string $reference,
        public readonly string $scheduledFor,
        public readonly string $address,
        public readonly array $categories = [],
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = $this->frontendUrl('/dashboard');

        return $this->ecoCycleMail($notifiable, "Pickup request {$this->reference} received", 'pickup-confirmed', [
            'reference' => $this->reference,
            'scheduledFor' => $this->scheduledFor,
            'address' => $this->address,
            'categories' => $this->categories,
            'trackUrl' => $url,
        ], 'Track your pickup', $url);
    }
}
