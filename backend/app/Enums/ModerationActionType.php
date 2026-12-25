<?php

namespace App\Enums;

/** STEP 20: what staff decided about a reported thing or person. "suspend" = marketplace and reuse board only. */
enum ModerationActionType: string
{
    case Keep = 'keep';
    case Hide = 'hide';
    case Remove = 'remove';
    case Warn = 'warn';
    case Suspend = 'suspend';

    public function label(): string
    {
        return match ($this) {
            self::Keep => 'Kept: no problem found',
            self::Hide => 'Hidden',
            self::Remove => 'Removed',
            self::Warn => 'Warning',
            self::Suspend => 'Suspended from the marketplace and reuse board',
        };
    }
}
