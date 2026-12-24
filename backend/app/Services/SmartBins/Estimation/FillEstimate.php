<?php

namespace App\Services\SmartBins\Estimation;

use App\Enums\EstimateConfidence;
use App\Enums\FillEstimateState;
use Carbon\CarbonInterface;

/** The result of a FillLevelEstimator (STEP 15). Not a reading. */
final class FillEstimate
{
    public function __construct(
        public readonly FillEstimateState $state,
        public readonly ?string $reason = null,
        public readonly ?int $estimatedLevel = null,
        public readonly ?float $ratePerHour = null,
        public readonly ?int $basedOnLevel = null,
        public readonly ?CarbonInterface $basedOnReadingAt = null,
        public readonly ?CarbonInterface $almostFullAt = null,
        public readonly ?CarbonInterface $fullAt = null,
        public readonly ?EstimateConfidence $confidence = null,
        public readonly ?string $confidenceReason = null,
        public readonly int $periodsUsed = 0,
        public readonly int $readingsUsed = 0,
    ) {}

    public static function notEnoughData(string $reason, int $periods = 0, int $readings = 0): self
    {
        return new self(FillEstimateState::NotEnoughData, $reason, periodsUsed: $periods, readingsUsed: $readings);
    }

    public static function notApplicable(string $reason): self
    {
        return new self(FillEstimateState::NotApplicable, $reason);
    }
}
