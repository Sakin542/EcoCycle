<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsEcoCycleMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email for a verification or cleanup event (STEP 09): report approved, more
 * evidence requested, duplicate confirmed, cleanup assigned / rescheduled, completion
 * submitted or reviewed. Queued: run `php artisan queue:work` to deliver. Sent only by
 * WorkflowNotifier, which also writes the matching in-app notification.
 */
class WorkflowUpdateNotification extends Notification implements ShouldQueue
{
    use BuildsEcoCycleMail, Queueable;

    /** @param array<string, string> $rows extra receipt lines, label => value */
    public function __construct(
        public readonly string $event,
        public readonly string $headline,
        public readonly string $intro,
        public readonly string $reference,
        public readonly string $title,
        public readonly string $path,
        public readonly ?string $reason = null,
        public readonly array $rows = [],
        public readonly string $actionText = 'View the report',
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = $this->frontendUrl($this->path);

        return $this->ecoCycleMail($notifiable, "{$this->headline} ({$this->reference})", 'workflow-update', [
            'label' => match (true) {
                str_starts_with($this->event, 'collection') || str_starts_with($this->event, 'route') || str_starts_with($this->event, 'pickup') || str_starts_with($this->event, 'recurring') => 'Collection update',
                str_starts_with($this->event, 'cleanup') => 'Cleanup update',
                str_starts_with($this->event, 'vehicle') => 'Vehicle update',
                // STEP 20: verification results, accepted offers and disputes.
                str_starts_with($this->event, 'verification') || str_starts_with($this->event, 'marketplace') || str_starts_with($this->event, 'dispute') => 'Marketplace update',
                default => 'Waste report update',
            },
            'headline' => $this->headline,
            'intro' => $this->intro,
            'reference' => $this->reference,
            'title' => $this->title,
            'rows' => $this->rows,
            'reason' => $this->reason,
            'detailsUrl' => $url,
            'actionText' => $this->actionText,
        ], $this->actionText, $url);
    }
}
