<?php

namespace App\Services\SmartBins\Estimation;

use App\Models\SmartBin;
use App\Models\SmartBinReading;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Estimates how full a bin is now from its past readings (STEP 15). Bound to BinFillEstimator
 * in AppServiceProvider; the machine-learning steps (34-38) can bind their own model instead.
 *
 * An implementation must never invent a number: return FillEstimate::notEnoughData() or
 * notApplicable() when it cannot estimate. It must not write anything.
 */
interface FillLevelEstimator
{
    /** A short, stable name stored with every estimate, e.g. "median-rate-v1". */
    public function method(): string;

    /**
     * @param  Collection<int, SmartBinReading>  $readings  this bin's readings from the history window, oldest first
     */
    public function estimate(SmartBin $bin, Collection $readings, CarbonInterface $now): FillEstimate;
}
