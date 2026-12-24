<?php

namespace App\Services\Recycling;

use App\Enums\NotificationType;
use App\Models\Notification;
use App\Models\RecyclingSubmission;
use App\Models\User;

/**
 * In-app messages about a resident's recycling submission (STEP 18): accepted, rejected,
 * received, completed, expired and the reminder the day before a drop-off. Each is sent once
 * (dedupe key per submission and event) and arrives live on users.{id}.
 */
class SubmissionNotifier
{
    public function accepted(RecyclingSubmission $s): void
    {
        $this->send($s, 'accepted', "{$s->submission_code} accepted", $s->isPickup()
            ? "{$this->center($s)} will take your recyclables. Your pickup on {$this->day($s)} goes ahead as booked."
            : "{$this->center($s)} expects you on {$this->day($s)}. Show the code {$s->submission_code} at the counter.");
    }

    public function rejected(RecyclingSubmission $s): void
    {
        $this->send($s, 'rejected', "{$s->submission_code} not accepted", "{$this->center($s)} could not accept it. Reason: {$s->reason}");
    }

    public function received(RecyclingSubmission $s): void
    {
        $this->send($s, 'received', "{$s->submission_code} received", "{$this->center($s)} received your recyclables and is weighing and checking them.");
    }

    public function completed(RecyclingSubmission $s, string $acceptedKg): void
    {
        $this->send($s, 'completed', "{$s->submission_code} completed", "{$this->center($s)} accepted {$acceptedKg} kg. Thank you for recycling!");
    }

    public function expired(RecyclingSubmission $s): void
    {
        $this->send($s, 'expired', "{$s->submission_code} expired", "The drop-off planned for {$this->day($s)} did not arrive, so it has expired. You can create a new one.");
    }

    public function reminder(RecyclingSubmission $s): void
    {
        $this->send($s, 'reminder:'.$s->planned_date->toDateString(), "Drop-off tomorrow: {$s->submission_code}",
            "Bring your recyclables to {$this->center($s)} tomorrow ({$this->day($s)}) and show the code {$s->submission_code}.");
    }

    private function center(RecyclingSubmission $s): string
    {
        return $s->center?->name ?? 'The recycling center';
    }

    private function day(RecyclingSubmission $s): string
    {
        return $s->planned_date->format('D j M');
    }

    private function send(RecyclingSubmission $s, string $event, string $title, string $message): void
    {
        $user = $s->user;
        $key = "recycling-submission:{$s->id}:{$event}";
        if (! $user instanceof User || ! $user->isActive() || Notification::query()->where('user_id', $user->id)->where('data->dedupe_key', $key)->exists()) {
            return;
        }
        $user->appNotifications()->create([
            'title' => mb_substr($title, 0, 255), 'message' => $message, 'type' => NotificationType::System,
            'data' => ['event' => 'recycling_submission', 'dedupe_key' => $key, 'path' => "/dashboard/recycling/{$s->id}", 'recycling_submission_id' => $s->id],
        ]);
    }
}
