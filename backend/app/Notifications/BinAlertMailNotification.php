<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsEcoCycleMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A smart bin alert email (STEP 16): an overflow (at once), a reminder, a combined message or
 * the daily summary. Queued (default queue). Sent only by BinAlertNotifier, once per recipient.
 */
class BinAlertMailNotification extends Notification implements ShouldQueue
{
    use BuildsEcoCycleMail, Queueable;

    /** @param array<string, string> $rows label => value */
    public function __construct(
        public readonly string $subject,
        public readonly string $headline,
        public readonly string $intro,
        public readonly string $receiptTitle,
        public readonly array $rows,
        public readonly string $path = '/admin/smart-bin-alerts',
        public readonly string $actionText = 'Open the bin alerts',
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = $this->frontendUrl($this->path);

        return $this->ecoCycleMail($notifiable, $this->subject, 'bin-alert', [
            'headline' => $this->headline,
            'intro' => $this->intro,
            'receiptTitle' => $this->receiptTitle,
            'rows' => $this->rows,
            'detailsUrl' => $url,
            'actionText' => $this->actionText,
        ], $this->actionText, $url);
    }
}
