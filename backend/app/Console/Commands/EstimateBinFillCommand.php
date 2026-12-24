<?php

namespace App\Console\Commands;

use App\Services\SmartBins\Estimation\FillEstimateService;
use Illuminate\Console\Command;

/**
 * STEP 15, hourly: recalculates every bin's fill estimate. Estimates are stored apart and are
 * never readings. New readings refresh their own bin straight away.
 */
class EstimateBinFillCommand extends Command
{
    protected $signature = 'ecocycle:estimate-bin-fill';

    protected $description = 'Recalculate the fill estimates of all smart bins';

    public function handle(FillEstimateService $estimates): int
    {
        $r = $estimates->refreshAll();
        $this->info("Recalculated {$r['bins']} bin(s); {$r['estimated']} have an estimate.");

        return self::SUCCESS;
    }
}
