<?php

namespace App\Enums;

/** Whether a recycling center takes waste (STEP 17). "Open now" also needs its hours. */
enum CenterOperatingStatus: string
{
    case Open = 'open';
    case TemporarilyClosed = 'temporarily_closed';
    case Full = 'full';
    case PermanentlyClosed = 'permanently_closed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::TemporarilyClosed => 'Temporarily closed',
            self::Full => 'Full (not taking waste)',
            self::PermanentlyClosed => 'Permanently closed',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
