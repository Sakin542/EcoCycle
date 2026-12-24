<?php

namespace App\Console\Commands;

use App\Services\SmartBins\BinInspectionService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * STEP 15, daily: makes the due bin inspections for today (Dhaka). Safe to run twice: one
 * inspection per schedule and date, and none while the last is still due (that one is marked
 * overdue instead).
 */
class CreateBinInspectionsCommand extends Command
{
    protected $signature = 'ecocycle:create-bin-inspections {--date= : Treat this day (Y-m-d) as today}';

    protected $description = 'Create due bin inspections from the inspection schedules';

    public function handle(BinInspectionService $inspections): int
    {
        $today = $this->option('date')
            ? Carbon::parse($this->option('date'), config('ecocycle.collection.timezone'))->startOfDay()
            : $inspections->today();
        $r = $inspections->createDue($today);
        $this->info("Created {$r['created']} inspection(s); marked {$r['overdue']} overdue ({$today->toDateString()}).");

        return self::SUCCESS;
    }
}
