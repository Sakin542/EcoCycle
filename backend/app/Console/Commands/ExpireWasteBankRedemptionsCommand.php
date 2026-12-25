<?php

namespace App\Console\Commands;

use App\Services\WasteBank\DepositService;
use App\Services\WasteBank\RedemptionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** STEP 19, daily: approved payouts not paid within 14 days expire and their hold goes back (once). */
class ExpireWasteBankRedemptionsCommand extends Command
{
    protected $signature = 'ecocycle:expire-waste-bank-redemptions';

    protected $description = 'Expire approved waste bank payouts that were not paid in time';

    public function handle(RedemptionService $redemptions, DepositService $deposits): int
    {
        if (! $deposits->ready() || ! Schema::hasTable('waste_bank_redemptions')) {
            $this->warn('The waste bank tables do not exist yet. Run the Step 19 migration first.');

            return self::SUCCESS;
        }
        $this->info('Expired '.$redemptions->expireDue().' payout(s).');

        return self::SUCCESS;
    }
}
