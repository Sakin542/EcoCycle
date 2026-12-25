<?php

namespace App\Console\Commands;

use App\Services\Marketplace\ListingService;
use App\Services\Marketplace\OrganizationVerificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** STEP 20, daily: listings past their date expire; verifications warn 30 days ahead, then expire. Safe to run twice. */
class MarketplaceDailyCommand extends Command
{
    protected $signature = 'ecocycle:marketplace-daily';

    protected $description = 'Expire marketplace listings and organization verifications; warn before verifications end';

    public function handle(ListingService $listings, OrganizationVerificationService $verifications): int
    {
        if (! Schema::hasTable('marketplace_listings')) {
            $this->warn('The marketplace tables do not exist yet. Run the Step 20 migrations first.');

            return self::SUCCESS;
        }
        $n = $listings->expireDue();
        $v = $verifications->expireDue();
        $extra = app()->bound('marketplace.daily') ? app('marketplace.daily')() : '';
        $this->info("Expired {$n} listing(s); verifications: {$v['warned']} warned, {$v['expired']} expired. {$extra}");

        return self::SUCCESS;
    }
}
