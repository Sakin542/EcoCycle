<?php

namespace App\Console\Commands;

use App\Models\RouteLivePosition;
use Illuminate\Console\Command;

/**
 * STEP 13: deletes live route positions older than ecocycle.routes.position_retention_hours
 * (a phone that stopped sending, a route left open). Scheduled every 15 minutes.
 */
class PruneRoutePositionsCommand extends Command
{
    protected $signature = 'ecocycle:prune-route-positions';

    protected $description = 'Delete collectors\' live route positions older than the retention period';

    public function handle(): int
    {
        $hours = (int) config('ecocycle.routes.position_retention_hours');
        $deleted = RouteLivePosition::query()->where('recorded_at', '<', now()->subHours($hours))->delete();
        $this->info("Deleted {$deleted} position(s) older than {$hours} hours.");

        return self::SUCCESS;
    }
}
