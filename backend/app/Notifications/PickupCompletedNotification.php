<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsEcoCycleMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Template for the pickup module: confirms collection and the points earned. */
class PickupCompletedNotification extends Notification
{
    use BuildsEcoCycleMail, Queueable;

    public function __construct(
        public readonly string $reference,
        public readonly float $weightKg,
        public readonly int $pointsEarned,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = $this->frontendUrl('/dashboard');

        return $this->ecoCycleMail($notifiable, "Pickup {$this->reference} completed", 'pickup-completed', [
            'reference' => $this->reference,
            // 12.50 -> "12.5", 12.00 -> "12"
            'weight' => rtrim(rtrim(number_format($this->weightKg, 2), '0'), '.'),
            'points' => $this->pointsEarned,
            'rewardsUrl' => $url,
        ], 'See my rewards', $url);
    }
}
