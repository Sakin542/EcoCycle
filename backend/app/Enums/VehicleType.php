<?php

namespace App\Enums;

/** Collection vehicle kinds. Stored as a string column; validate with Rule::enum(). */
enum VehicleType: string
{
    case Van = 'van';
    case Truck = 'truck';
    case Pickup = 'pickup';
    case RickshawVan = 'rickshaw_van';
    case ElectricCart = 'electric_cart';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
