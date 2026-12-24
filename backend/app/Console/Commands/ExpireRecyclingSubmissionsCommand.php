<?php

namespace App\Console\Commands;

use App\Services\Recycling\SubmissionLifecycle;
use Illuminate\Console\Command;

/** STEP 18, daily: drop-offs that did not arrive expire; reminders for tomorrow's drop-offs. Safe to run twice. */
class ExpireRecyclingSubmissionsCommand extends Command
{
    protected $signature = 'ecocycle:recycling-submissions';

    protected $description = 'Expire drop-offs that did not arrive and remind residents of tomorrow\'s drop-offs';

    public function handle(SubmissionLifecycle $lifecycle): int
    {
        $this->info('Expired '.$lifecycle->expireDue().' submission(s); sent '.$lifecycle->remindTomorrow().' reminder(s).');

        return self::SUCCESS;
    }
}
