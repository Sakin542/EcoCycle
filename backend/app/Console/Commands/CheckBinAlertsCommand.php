<?php

namespace App\Console\Commands;

use App\Services\SmartBins\Alerts\BinAlertNotifier;
use App\Services\SmartBins\Alerts\BinAlertService;
use Illuminate\Console\Command;

/**
 * STEP 16, every 15 minutes: checks every bin's alerts (missed ones, "no recent update", old ones
 * to resolve) and sends overflow reminders (2 h and 6 h, once each). Running it twice changes nothing.
 */
class CheckBinAlertsCommand extends Command
{
    protected $signature = 'ecocycle:check-bin-alerts';

    protected $description = 'Open missed smart bin alerts, resolve old ones and send overflow reminders';

    public function handle(BinAlertService $alerts, BinAlertNotifier $notifier): int
    {
        $r = $alerts->evaluateAll();
        $reminders = $notifier->reminders();
        $this->info("Checked {$r['bins']} bin(s): {$r['opened']} alert(s) opened, {$r['resolved']} resolved, {$reminders} reminder(s) sent.");

        return self::SUCCESS;
    }
}
