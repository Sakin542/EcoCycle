<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsEcoCycleMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Template for the pickup module: tells a resident which agent is coming and when. */
class PickupAssignedNotification extends Notification
{
    use BuildsEcoCycleMail, Queueable;

    public function __construct(
        public readonly string $reference,
        public readonly string $agentName,
        public readonly string $scheduledFor,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = $this->frontendUrl('/dashboard');

        return $this->ecoCycleMail($notifiable, "A collection agent is assigned to pickup {$this->reference}", 'pickup-assigned', [
            'reference' => $this->reference,
            'agentName' => $this->agentName,
            'scheduledFor' => $this->scheduledFor,
            'detailsUrl' => $url,
        ], 'View pickup details', $url);
    }
}
