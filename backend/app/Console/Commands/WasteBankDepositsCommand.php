<?php

namespace App\Console\Commands;

use App\Enums\SubmissionStatus;
use App\Models\RecyclingSubmission;
use App\Services\WasteBank\DepositService;
use Illuminate\Console\Command;

/**
 * STEP 19, hourly: completed submissions without a deposit get one, and deposits waiting for a
 * price are calculated again. Only submissions received on or after
 * ecocycle.waste_bank.deposits_from (empty = off), so old ones are never paid by surprise.
 * Running it twice changes nothing.
 */
class WasteBankDepositsCommand extends Command
{
    protected $signature = 'ecocycle:waste-bank-deposits';

    protected $description = 'Create missing waste bank deposits and retry deposits that wait for a price';

    public function handle(DepositService $deposits): int
    {
        if (! $deposits->ready()) {
            $this->warn('The waste bank tables do not exist yet. Run the Step 19 migration first.');

            return self::SUCCESS;
        }
        $from = config('ecocycle.waste_bank.deposits_from');
        if (! $from) {
            $this->info('Automatic deposits are off (WASTE_BANK_DEPOSITS_FROM is empty). Nothing done.');

            return self::SUCCESS;
        }
        $made = 0;
        RecyclingSubmission::query()->where('status', SubmissionStatus::Completed->value)->whereDoesntHave('deposit')
            ->where('completed_at', '>=', now()->parse($from, config('ecocycle.waste_bank.timezone'))->subDay())
            ->orderBy('id')->pluck('id')
            ->each(function (int $id) use ($deposits, &$made) {
                if ($deposits->createFor($id)) {
                    $made++;
                }
            });
        $priced = $deposits->retryPending();
        $this->info("Created {$made} deposit(s); {$priced} deposit(s) that waited for a price were calculated.");

        return self::SUCCESS;
    }
}
