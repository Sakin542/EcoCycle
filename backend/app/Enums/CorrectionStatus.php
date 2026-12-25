<?php

namespace App\Enums;

/** STEP 19: a deposit correction after a Step 18 weight or grade change. Stored as a string column. */
enum CorrectionStatus: string
{
    case Applied = 'applied';
    case Waiting = 'waiting';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::Applied => 'Applied',
            self::Waiting => 'Waiting for an admin',
            self::Dismissed => 'Not taken back',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Applied => '✓',
            self::Waiting => '⏳',
            self::Dismissed => '⊘',
        };
    }
}
