<?php

namespace App\Enums;

enum FuelUnit: string
{
    case Litre = 'litre';
    case CubicMetre = 'm3';
    case Kwh = 'kwh';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
