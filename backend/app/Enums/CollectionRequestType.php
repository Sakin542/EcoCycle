<?php

namespace App\Enums;

/** What kind of pickup a resident asks for (STEP 10). Decides which vehicles may be sent. */
enum CollectionRequestType: string
{
    case RegularHousehold = 'regular_household';
    case Recyclable = 'recyclable';
    case Organic = 'organic';
    case EWaste = 'e_waste';
    case Bulk = 'bulk';
    case Construction = 'construction';
    case Special = 'special';
    case ReportCleanup = 'report_cleanup';

    public function label(): string
    {
        return match ($this) {
            self::RegularHousehold => 'Regular household waste',
            self::Recyclable => 'Recyclable waste',
            self::Organic => 'Organic waste',
            self::EWaste => 'E-waste collection',
            self::Bulk => 'Bulk waste collection',
            self::Construction => 'Construction waste collection',
            self::Special => 'Special waste collection',
            self::ReportCleanup => 'Report-based cleanup collection',
        };
    }

    /**
     * Vehicle types that can carry this kind of waste. Large or heavy loads need a truck or
     * pickup; small household loads can go by van, rickshaw van or electric cart.
     *
     * @return list<VehicleType>
     */
    public function allowedVehicleTypes(): array
    {
        return match ($this) {
            self::Bulk, self::Construction => [VehicleType::Truck, VehicleType::Pickup],
            self::Special, self::EWaste => [VehicleType::Truck, VehicleType::Pickup, VehicleType::Van],
            self::ReportCleanup => [VehicleType::Truck, VehicleType::Pickup, VehicleType::Van],
            default => VehicleType::cases(),
        };
    }

    /** A vehicle must be assigned before the pickup can go ahead. */
    public function requiresVehicle(): bool
    {
        return in_array($this, [self::Bulk, self::Construction, self::Special, self::EWaste, self::ReportCleanup], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
