<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\WorkflowUpdateNotification;

/**
 * Vehicle notifications (STEP 12): an in-app row (pushed live over the WebSocket like every
 * notification) and, when asked, a queued email using the existing workflow email.
 * WorkflowNotifier stays for waste reports and collection requests; repeat protection for
 * vehicle reminders lives in vehicle_document_reminders, not here.
 */
class VehicleNotifier
{
    /** @param array<string, string> $rows */
    public function send(User $recipient, Vehicle $vehicle, string $event, string $headline, string $intro, string $path, bool $email = false, array $rows = [], array $data = []): void
    {
        if (! $recipient->isActive()) {
            return;
        }
        $recipient->appNotifications()->create([
            'title' => "{$headline} {$vehicle->vehicle_code}",
            'message' => ucfirst($intro),
            'type' => NotificationType::Vehicle,
            'data' => ['event' => $event, 'vehicle_id' => $vehicle->id, 'reference_number' => $vehicle->vehicle_code, 'path' => $path] + $data,
        ]);
        if ($email) {
            $recipient->notify(new WorkflowUpdateNotification($event, $headline, $intro, $vehicle->vehicle_code,
                trim($vehicle->vehicle_code.' · '.$vehicle->registration_number), $path, null, $rows, 'View the vehicle'));
        }
    }
}
