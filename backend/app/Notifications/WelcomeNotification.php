<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsEcoCycleMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent once, when the user verifies their email address. */
class WelcomeNotification extends Notification
{
    use BuildsEcoCycleMail, Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = $this->frontendUrl('/dashboard');

        return $this->ecoCycleMail($notifiable, 'Welcome to EcoCycle', 'welcome', [
            'dashboardUrl' => $url,
        ], 'Open your dashboard', $url);
    }
}
