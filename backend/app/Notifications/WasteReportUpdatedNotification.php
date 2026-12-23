<?php

namespace App\Notifications;

use App\Enums\WasteReportStatus;
use App\Models\WasteReport;
use App\Notifications\Concerns\BuildsEcoCycleMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails the reporter when their waste report is submitted or reaches an important
 * status. Queued: run `php artisan queue:work` to deliver. The matching in-app
 * notification is written by WasteReportService at the same time.
 */
class WasteReportUpdatedNotification extends Notification implements ShouldQueue
{
    use BuildsEcoCycleMail, Queueable;

    public function __construct(
        public readonly int $reportId,
        public readonly string $reference,
        public readonly string $title,
        public readonly WasteReportStatus $status,
        public readonly ?string $reason = null,
    ) {}

    public static function for(WasteReport $report, ?string $reason = null): self
    {
        return new self($report->id, $report->reference_number, $report->title, $report->status, $reason);
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** @return array{0: string, 1: string} headline, sentence */
    public static function copy(WasteReportStatus $status): array
    {
        return match ($status) {
            WasteReportStatus::Submitted => ['Report received.', 'thank you for your report. Our team will review it soon.'],
            WasteReportStatus::UnderReview => ['Your report is under review.', 'our team has started reviewing your report.'],
            WasteReportStatus::Verified => ['Your report is verified.', 'we checked your report and confirmed the waste problem.'],
            WasteReportStatus::Rejected => ['Your report was not accepted.', 'after review, we could not take your report forward.'],
            WasteReportStatus::Assigned => ['Your report is assigned.', 'a team member has been assigned to deal with the reported waste.'],
            WasteReportStatus::InProgress => ['Work has started.', 'the team is now working on the reported waste.'],
            WasteReportStatus::Resolved => ['Your report is resolved.', 'the reported waste problem has been dealt with. Thank you for helping.'],
            WasteReportStatus::Closed => ['Your report is closed.', 'your report is now closed. No further action is planned.'],
        };
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$headline, $intro] = self::copy($this->status);
        $url = $this->frontendUrl("/dashboard/waste-reports/{$this->reportId}");

        return $this->ecoCycleMail($notifiable, "{$headline} ({$this->reference})", 'waste-report-update', [
            'headline' => $headline,
            'intro' => $intro,
            'reference' => $this->reference,
            'title' => $this->title,
            'statusLabel' => $this->status->label(),
            'reason' => $this->reason,
            'detailsUrl' => $url,
        ], 'View your report', $url);
    }
}
