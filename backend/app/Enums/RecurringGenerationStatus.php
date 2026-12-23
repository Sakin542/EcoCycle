<?php

namespace App\Enums;

/** Outcome of generating one occurrence of a recurring pickup. */
enum RecurringGenerationStatus: string
{
    case Generated = 'generated';
    case Skipped = 'skipped';
    case Failed = 'failed';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
