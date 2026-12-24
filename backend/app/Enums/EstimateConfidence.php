<?php

namespace App\Enums;

/** How far to trust a fill estimate (STEP 15). The rules are in bin-monitoring.md. */
enum EstimateConfidence: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
