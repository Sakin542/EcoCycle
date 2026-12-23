<?php

namespace App\Enums;

enum MaintenanceType: string
{
    case Service = 'service';
    case Repair = 'repair';
    case Tyre = 'tyre';
    case Inspection = 'inspection';
    case Cleaning = 'cleaning';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
