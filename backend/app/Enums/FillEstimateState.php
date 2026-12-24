<?php

namespace App\Enums;

/** STEP 15: an estimate exists, there is not enough data, or estimates do not apply to the bin. */
enum FillEstimateState: string
{
    case Estimated = 'estimated';
    case NotEnoughData = 'not_enough_data';
    case NotApplicable = 'not_applicable';

    public function label(): string
    {
        return match ($this) {
            self::Estimated => 'Estimated',
            self::NotEnoughData => 'Not enough data',
            self::NotApplicable => 'No estimate',
        };
    }
}
