<?php

namespace App\Events;

use App\Models\SmartBin;
use App\Models\SmartBinOverflowEvent;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A bin started overflowing (STEP 14): fired once per overflow event, after the reading or
 * report is saved. Nothing listens yet; alerts are added in STEP 16.
 */
class BinOverflowDetected
{
    use Dispatchable;

    public function __construct(public SmartBin $bin, public SmartBinOverflowEvent $event) {}
}
