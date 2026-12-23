<?php

namespace App\Console\Commands;

use App\Enums\CollectionRequestStatus;
use App\Models\CollectionRequest;
use App\Services\CollectionRequestService;
use App\Services\CollectionSchedulingService;
use Illuminate\Console\Command;

/** Reminds residents the day before a scheduled pickup (STEP 10). Scheduled daily at 18:00. */
class SendPickupRemindersCommand extends Command
{
    protected $signature = 'ecocycle:send-pickup-reminders';

    protected $description = "Remind residents about tomorrow's pickups";

    public function handle(CollectionRequestService $requests, CollectionSchedulingService $scheduling): int
    {
        $tomorrow = $scheduling->today()->addDay()->toDateString();
        $count = 0;

        CollectionRequest::query()
            ->whereDate('requested_date', $tomorrow)
            ->whereIn('status', [CollectionRequestStatus::Scheduled->value, CollectionRequestStatus::Assigned->value])
            ->with(['timeSlot', 'user'])
            ->chunkById(200, function ($batch) use ($requests, $scheduling, $tomorrow, &$count) {
                foreach ($batch as $request) {
                    $requests->notifyResident($request, 'pickup_reminder', 'Pickup tomorrow.',
                        "a reminder that your pickup is on {$scheduling->when($request)}. Please have your waste ready.",
                        email: false, dedupeKey: "pickup_reminder:{$tomorrow}");
                    $count++;
                }
            });

        $this->info("{$count} reminder(s) sent for {$tomorrow}.");

        return self::SUCCESS;
    }
}
