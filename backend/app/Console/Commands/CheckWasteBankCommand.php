<?php

namespace App\Console\Commands;

use App\Services\WasteBank\DepositService;
use App\Services\WasteBank\WasteBankCheckService;
use App\Services\WasteBank\WasteBankNotifier;
use Illuminate\Console\Command;

/**
 * STEP 19, daily: compares balances, holds and totals with the ledger and points with deposits.
 * Differences go to the admins and the admin page. It never repairs anything by itself.
 */
class CheckWasteBankCommand extends Command
{
    protected $signature = 'ecocycle:check-waste-bank';

    protected $description = 'Compare waste bank balances, holds and points with the ledger (report only)';

    public function handle(WasteBankCheckService $check, WasteBankNotifier $notify, DepositService $deposits): int
    {
        if (! $deposits->ready()) {
            $this->warn('The waste bank tables do not exist yet. Run the Step 19 migration first.');

            return self::SUCCESS;
        }
        $r = $check->run();
        if (! $r['problems']) {
            $this->info("Checked {$r['accounts']} account(s) and {$r['deposits']} deposit(s): everything matches.");

            return self::SUCCESS;
        }
        foreach ($r['problems'] as $p) {
            $this->error($p);
        }
        $notify->checkFailed(count($r['problems']).' waste bank difference(s) found', $r['problems'], 'check:'.now()->format('Y-m-d').':'.md5(implode('|', $r['problems'])));

        return self::FAILURE;
    }
}
