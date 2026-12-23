<?php

namespace App\Enums;

enum UsagePurpose: string
{
    case Collection = 'collection';
    case Cleanup = 'cleanup';
    case Maintenance = 'maintenance';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
