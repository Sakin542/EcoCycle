<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsEcoCycleMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells a resident which agent is coming and when. Queued (STEP 11). */
class PickupAssignedNotification extends Notification implements ShouldQueue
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
