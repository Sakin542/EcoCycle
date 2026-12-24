<?php

namespace App\Console\Commands;

use App\Services\RecyclingCenterService;
use Illuminate\Console\Command;

/** STEP 17, daily: temporarily closed centers whose reopens_on has come open again. */
class ReopenRecyclingCentersCommand extends Command
{
    protected $signature = 'ecocycle:reopen-recycling-centers';

    protected $description = 'Open temporarily closed recycling centers on their reopening date';

    public function handle(RecyclingCenterService $centers): int
    {
        $this->info('Reopened '.$centers->reopenDue().' center(s).');

        return self::SUCCESS;
    }
}
