<?php

namespace Database\Factories;

use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Vehicle> */
class VehicleFactory extends Factory
{
    public function definition(): array
    {
        $type = fake()->randomElement(VehicleType::cases());

        return [
            'vehicle_code' => 'VEH-'.fake()->unique()->numerify('####'),
            // Bangladeshi plate format, e.g. "DHAKA METRO-TA 11-2345" (fictional numbers).
            'registration_number' => 'DHAKA METRO-'.fake()->randomElement(['TA', 'NA', 'MA']).' '.fake()->unique()->numerify('##-####'),
            'vehicle_type' => $type,
            'capacity' => match ($type) {
                VehicleType::Truck => 5000,
                VehicleType::Van, VehicleType::Pickup => 1500,
                VehicleType::RickshawVan => 300,
                VehicleType::ElectricCart => 200,
            },
            'current_status' => VehicleStatus::Available,
            'current_latitude' => null,
            'current_longitude' => null,
        ];
    }
}
