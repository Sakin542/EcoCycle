<?php

namespace App\Console\Commands;

use App\Services\SmartBins\Alerts\BinAlertNotifier;
use Illuminate\Console\Command;

/** STEP 16, daily at 08:00: one summary email (full, damaged, no recent update); none when empty. */
class SendBinAlertSummaryCommand extends Command
{
    protected $signature = 'ecocycle:send-bin-alert-summary';

    protected $description = 'Email the daily summary of open smart bin alerts';

    public function handle(BinAlertNotifier $notifier): int
    {
        $sent = $notifier->dailySummary();
        $this->info("Sent {$sent} summary email(s).");

        return self::SUCCESS;
    }
}
