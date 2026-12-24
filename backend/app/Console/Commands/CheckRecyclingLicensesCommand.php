<?php

namespace App\Console\Commands;

use App\Services\RecyclingCenters\CenterNotifier;
use Illuminate\Console\Command;

/** STEP 17, daily: warn admins about licenses that expire within 30 days (once per expiry date). */
class CheckRecyclingLicensesCommand extends Command
{
    protected $signature = 'ecocycle:check-recycling-licenses';

    protected $description = 'Warn admins about recycling center licenses that expire soon';

    public function handle(CenterNotifier $notify): int
    {
        $this->info('Warned about '.$notify->licenseWarnings().' license(s).');

        return self::SUCCESS;
    }
}
