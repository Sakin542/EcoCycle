<?php

namespace Database\Factories\Support;

/**
 * Real Bangladeshi divisions, districts and upazilas with approximate district
 * centre coordinates, for realistic development data. No personal data.
 */
final class BangladeshLocations
{
    /** @var array<string, array<string, array{lat: float, lng: float, upazilas: list<string>}>> */
    public const DIVISIONS = [
        'Dhaka' => [
            'Dhaka' => ['lat' => 23.8103, 'lng' => 90.4125, 'upazilas' => ['Dhanmondi', 'Gulshan', 'Mirpur', 'Uttara', 'Mohammadpur']],
            'Gazipur' => ['lat' => 23.9999, 'lng' => 90.4203, 'upazilas' => ['Gazipur Sadar', 'Tongi']],
        ],
        'Chattogram' => [
            'Chattogram' => ['lat' => 22.3569, 'lng' => 91.7832, 'upazilas' => ['Panchlaish', 'Double Mooring', 'Kotwali']],
            "Cox's Bazar" => ['lat' => 21.4272, 'lng' => 92.0058, 'upazilas' => ["Cox's Bazar Sadar"]],
        ],
        'Rajshahi' => ['Rajshahi' => ['lat' => 24.3745, 'lng' => 88.6042, 'upazilas' => ['Boalia', 'Rajpara']]],
        'Khulna' => ['Khulna' => ['lat' => 22.8456, 'lng' => 89.5403, 'upazilas' => ['Khalishpur', 'Sonadanga']]],
        'Sylhet' => ['Sylhet' => ['lat' => 24.8949, 'lng' => 91.8687, 'upazilas' => ['Sylhet Sadar']]],
        'Barishal' => ['Barishal' => ['lat' => 22.7010, 'lng' => 90.3535, 'upazilas' => ['Barishal Sadar']]],
        'Rangpur' => ['Rangpur' => ['lat' => 25.7439, 'lng' => 89.2752, 'upazilas' => ['Rangpur Sadar']]],
        'Mymensingh' => ['Mymensingh' => ['lat' => 24.7471, 'lng' => 90.4203, 'upazilas' => ['Mymensingh Sadar']]],
    ];

    /** @return array{division: string, district: string, upazila: string, latitude: float, longitude: float} */
    public static function random(): array
    {
        $division = array_rand(self::DIVISIONS);
        $district = array_rand(self::DIVISIONS[$division]);
        $place = self::DIVISIONS[$division][$district];

        return [
            'division' => $division,
            'district' => $district,
            'upazila' => $place['upazilas'][array_rand($place['upazilas'])],
            // Within roughly 5 km of the district centre.
            'latitude' => round($place['lat'] + mt_rand(-450, 450) / 10000, 7),
            'longitude' => round($place['lng'] + mt_rand(-450, 450) / 10000, 7),
        ];
    }
}
