<?php

namespace App\Console\Commands;

use App\Services\VehicleReminderService;
use Illuminate\Console\Command;

/** Vehicle registration / insurance expiry reminders (STEP 12). Scheduled daily at 09:00. */
class SendVehicleDocumentRemindersCommand extends Command
{
    protected $signature = 'ecocycle:send-vehicle-document-reminders';

    protected $description = 'Remind staff (and the assigned collector) about vehicle documents that expire soon or have expired';

    public function handle(VehicleReminderService $reminders): int
    {
        $result = $reminders->run();
        $this->info("{$result['sent']} reminder(s) sent for {$result['documents']} document(s).");

        return self::SUCCESS;
    }
}
