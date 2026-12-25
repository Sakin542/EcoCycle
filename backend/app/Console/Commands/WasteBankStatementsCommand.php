<?php

namespace App\Console\Commands;

use App\Jobs\WasteBank\GenerateStatementJob;
use App\Services\WasteBank\DepositService;
use App\Services\WasteBank\StatementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 19, on the 1st at 02:00 (Dhaka): one job per account with entries or a balance for last
 * month. Running it twice makes no second statement (UNIQUE account + month).
 */
class WasteBankStatementsCommand extends Command
{
    protected $signature = 'ecocycle:waste-bank-statements {--month= : YYYY-MM, default last month}';

    protected $description = 'Queue the monthly waste bank statements (PDF)';

    public function handle(StatementService $statements, DepositService $deposits): int
    {
        if (! $deposits->ready() || ! Schema::hasTable('waste_bank_statements')) {
            $this->warn('The waste bank tables do not exist yet. Run the Step 19 migration first.');

            return self::SUCCESS;
        }
        $month = $this->option('month') ?: $statements->lastMonth();
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $this->error('Use --month=YYYY-MM.');

            return self::FAILURE;
        }
        $ids = $statements->accountsFor($month);
        $ids->each(fn (int $id) => GenerateStatementJob::dispatch($id, $month));
        $this->info("Queued {$ids->count()} statement(s) for {$month}.");

        return self::SUCCESS;
    }
}
