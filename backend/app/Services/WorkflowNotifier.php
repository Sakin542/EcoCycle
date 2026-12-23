<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\CollectionRequest;
use App\Models\CollectionRoute;
use App\Models\Notification;
use App\Models\User;
use App\Models\WasteReport;
use App\Notifications\WorkflowUpdateNotification;

/**
 * Sends STEP 09 (verification, cleanup), STEP 10 (collection) and STEP 13 (route) notifications through the existing system: an
 * in-app row in user_notifications plus a queued email. Callers notify only after a real
 * state change has been committed, and the same event (same dedupe key) for the same user
 * and report is never sent twice within DEDUPE_MINUTES (double clicks, retried requests).
 * Pass a dedupe key that includes what changed when repeats are meaningful, such as the
 * new time of a rescheduled cleanup.
 */
class WorkflowNotifier
{
    public const DEDUPE_MINUTES = 10;

    /**
     * @param  array<string, string>  $rows  extra email receipt lines
     * @param  array<string, mixed>  $data  extra keys for the in-app notification
     */
    public function send(
        ?User $recipient,
        WasteReport|CollectionRequest|CollectionRoute $subject,
        string $event,
        string $headline,
        string $intro,
        string $path,
        ?string $reason = null,
        array $rows = [],
        array $data = [],
        bool $email = true,
        ?string $dedupeKey = null,
        string $actionText = 'View the report',
    ): void {
        if (! $recipient || ! $recipient->isActive()) {
            return;
        }

        [$type, $reference, $title] = match (true) {
            $subject instanceof CollectionRequest => ['collection_request', (string) $subject->request_code, $subject->request_type?->label() ?? 'Waste collection'],
            $subject instanceof CollectionRoute => ['collection_route', (string) $subject->route_code, $subject->name],
            default => ['waste_report', (string) $subject->reference_number, $subject->title],
        };
        $key = $dedupeKey ?? $event.(isset($data['cleanup_assignment_id']) ? ':'.$data['cleanup_assignment_id'] : '');
        $data = ['event' => $event, 'dedupe_key' => $key, 'subject' => $type, "{$type}_id" => $subject->id, 'reference_number' => $reference, 'path' => $path] + $data;
        if ($this->recentlySent($recipient, $key, $type, $subject->id)) {
            return;
        }

        $recipient->appNotifications()->create([
            'title' => "{$headline} {$reference}",
            'message' => ucfirst($intro).($reason ? " Note from the team: {$reason}" : ''),
            'type' => match (true) {
                $type === 'collection_request', $type === 'collection_route' => NotificationType::Pickup,
                str_starts_with($event, 'cleanup') => NotificationType::Cleanup,
                default => NotificationType::Report,
            },
            'data' => $data,
        ]);

        if ($email) {
            $recipient->notify(new WorkflowUpdateNotification(
                $event, $headline, $intro, $reference, $title, $path, $reason, $rows, $actionText,
            ));
        }
    }

    private function recentlySent(User $recipient, string $key, string $type, int $subjectId): bool
    {
        return Notification::query()
            ->where('user_id', $recipient->id)
            ->where('created_at', '>=', now()->subMinutes(self::DEDUPE_MINUTES))
            ->where('data->dedupe_key', $key)
            ->where("data->{$type}_id", $subjectId)
            ->exists();
    }
}
