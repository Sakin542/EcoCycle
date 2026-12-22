<?php

namespace Database\Factories\Support;

/**
 * Random real places from resources/data/bangladesh-locations.json (the same
 * data the API validates against), so generated addresses always pass validation.
 * Works without the Laravel container (plain unit tests).
 */
final class BangladeshLocations
{
    /** @var array<string, mixed>|null */
    private static ?array $tree = null;

    /** @return list<array<string, mixed>> divisions with nested districts and upazilas */
    public static function divisions(): array
    {
        self::$tree ??= json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/data/bangladesh-locations.json'), true);

        return self::$tree['divisions'];
    }

    /** @return array{division: string, district: string, upazila: string, latitude: float, longitude: float} */
    public static function random(): array
    {
        $division = self::divisions()[array_rand(self::divisions())];
        $district = $division['districts'][array_rand($division['districts'])];
        $upazila = $district['upazilas'][array_rand($district['upazilas'])];
        $lat = $upazila['lat'] ?? $district['lat'];
        $lng = $upazila['lng'] ?? $district['lng'];

        return [
            'division' => $division['name'],
            'district' => $district['name'],
            'upazila' => $upazila['name'],
            // Within roughly 2 km of the upazila centre.
            'latitude' => round($lat + mt_rand(-180, 180) / 10000, 7),
            'longitude' => round($lng + mt_rand(-180, 180) / 10000, 7),
        ];
    }
}
