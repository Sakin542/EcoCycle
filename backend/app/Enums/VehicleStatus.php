<?php

namespace App\Enums;

/** Operational state of a vehicle. Stored as a string column; validate with Rule::enum(). */
enum VehicleStatus: string
{
    case Available = 'available';
    case InService = 'in_service';
    case Maintenance = 'maintenance';
    case Retired = 'retired';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
