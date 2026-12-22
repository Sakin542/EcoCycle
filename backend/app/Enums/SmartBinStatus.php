<?php

namespace App\Enums;

/** State of an IoT smart bin. Stored as a string column; validate with Rule::enum(). */
enum SmartBinStatus: string
{
    case Active = 'active';
    case Full = 'full';
    case Maintenance = 'maintenance';
    case Offline = 'offline';
    case Inactive = 'inactive';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
