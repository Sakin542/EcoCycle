<?php

namespace App\Console\Commands;

use App\Jobs\GenerateRecurringPickups;
use App\Services\CollectionSchedulingService;
use App\Services\RecurringPickupService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Queues generation of upcoming recurring pickups (STEP 10). Scheduled daily at 00:15. */
class GenerateRecurringPickupsCommand extends Command
{
    protected $signature = 'ecocycle:generate-recurring-pickups
        {--date= : Treat this Y-m-d date as today}
        {--sync : Generate now in this process instead of queueing a job per schedule}';

    protected $description = 'Create the collection requests for recurring pickups that are coming up';

    public function handle(RecurringPickupService $recurring, CollectionSchedulingService $scheduling): int
    {
        $today = $this->option('date')
            ? Carbon::parse($this->option('date'), config('ecocycle.collection.timezone'))->startOfDay()
            : $scheduling->today();

        $ids = $recurring->dueScheduleIds($today);
        foreach ($ids as $id) {
            $this->option('sync')
                ? GenerateRecurringPickups::dispatchSync($id, $today->toDateString())
                : GenerateRecurringPickups::dispatch($id, $today->toDateString());
        }

        $this->info(sprintf('%d recurring schedule(s) %s for %s.', $ids->count(), $this->option('sync') ? 'processed' : 'queued', $today->toDateString()));

        return self::SUCCESS;
    }
}
