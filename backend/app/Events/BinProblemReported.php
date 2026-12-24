<?php

namespace App\Events;

use App\Models\SmartBinProblemReport;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A new problem was reported on a bin (STEP 14), fired after it is saved; not for a repeat of
 * an open problem. Nothing listens yet; alerts are added in STEP 16.
 */
class BinProblemReported
{
    use Dispatchable;

    public function __construct(public SmartBinProblemReport $report) {}
}
