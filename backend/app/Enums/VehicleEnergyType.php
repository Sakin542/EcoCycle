<?php

namespace App\Enums;

/** What powers a vehicle. Manual vehicles (rickshaw vans) have no fuel logs. */
enum VehicleEnergyType: string
{
    case Diesel = 'diesel';
    case Petrol = 'petrol';
    case Cng = 'cng';
    case Lpg = 'lpg';
    case Electric = 'electric';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Diesel => 'Diesel',
            self::Petrol => 'Petrol',
            self::Cng => 'CNG',
            self::Lpg => 'LPG',
            self::Electric => 'Electric',
            self::Manual => 'Manual (pedal or push)',
        };
    }

    /** The unit fuel is bought in; null for manual vehicles. */
    public function unit(): ?FuelUnit
    {
        return match ($this) {
            self::Diesel, self::Petrol, self::Lpg => FuelUnit::Litre,
            self::Cng => FuelUnit::CubicMetre,
            self::Electric => FuelUnit::Kwh,
            self::Manual => null,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
